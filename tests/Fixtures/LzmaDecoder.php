<?php

namespace YSiteKit\Tests\Fixtures;

use RuntimeException;

/**
 * A plain LZMA1 decoder (after LZMA SDK's LzmaSpec.cpp) for the tests: reads
 * a bysquare body (lc=3, lp=0, pb=2, the size known) - the reference
 * implementation's QR strings and the kit's own.
 */
final class LzmaDecoder
{
    private string $in;

    private int $pos = 0;

    private int $range = 0xFFFFFFFF;

    private int $code = 0;

    /** @var array<string, array<int, int>> */
    private array $p = [];

    public static function decompress(string $body, int $size): string
    {
        return (new self($body))->decode($size);
    }

    private function __construct(string $body)
    {
        $this->in = $body;
        ord($body[0] ?? "\1") === 0 || throw new RuntimeException('bad first byte');
        $this->pos = 1;
        for ($i = 1; $i < 5; $i++) {
            $this->code = (($this->code << 8) | $this->byte()) & 0xFFFFFFFF;
        }
    }

    private function byte(): int
    {
        return $this->pos < strlen($this->in) ? ord($this->in[$this->pos++]) : 0;
    }

    private function normalize(): void
    {
        if ($this->range < 0x1000000) {
            $this->range = ($this->range << 8) & 0xFFFFFFFF;
            $this->code = (($this->code << 8) | $this->byte()) & 0xFFFFFFFF;
        }
    }

    private function bit(string $model, int $i): int
    {
        $prob = $this->p[$model][$i] ?? 1024;
        $bound = ($this->range >> 11) * $prob;
        if ($this->code < $bound) {
            $this->range = $bound;
            $this->p[$model][$i] = $prob + ((2048 - $prob) >> 5);
            $bit = 0;
        } else {
            $this->range -= $bound;
            $this->code -= $bound;
            $this->p[$model][$i] = $prob - ($prob >> 5);
            $bit = 1;
        }
        $this->normalize();

        return $bit;
    }

    private function direct(int $count): int
    {
        $result = 0;
        for (; $count > 0; $count--) {
            $this->range >>= 1;
            $bit = $this->code >= $this->range ? 1 : 0;
            if ($bit) {
                $this->code -= $this->range;
            }
            $result = ($result << 1) | $bit;
            $this->normalize();
        }

        return $result;
    }

    private function tree(string $model, int $bits): int
    {
        $m = 1;
        for ($i = 0; $i < $bits; $i++) {
            $m = ($m << 1) + $this->bit($model, $m);
        }

        return $m - (1 << $bits);
    }

    private function reverse(string $model, int $offset, int $bits): int
    {
        $m = 1;
        $symbol = 0;
        for ($i = 0; $i < $bits; $i++) {
            $bit = $this->bit($model, $offset + $m);
            $m = ($m << 1) + $bit;
            $symbol |= $bit << $i;
        }

        return $symbol;
    }

    private function length(string $kind, int $posState): int
    {
        if ($this->bit("{$kind}choice", 0) === 0) {
            return $this->tree("{$kind}low{$posState}", 3);
        }
        if ($this->bit("{$kind}choice2", 0) === 0) {
            return 8 + $this->tree("{$kind}mid{$posState}", 3);
        }

        return 16 + $this->tree("{$kind}high", 8);
    }

    private function distance(int $length): int
    {
        $lenState = min($length, 3);
        $slot = $this->tree("slot{$lenState}", 6);
        if ($slot < 4) {
            return $slot;
        }
        $directBits = ($slot >> 1) - 1;
        $dist = (2 | ($slot & 1)) << $directBits;
        if ($slot < 14) {
            return $dist + $this->reverse('pos', $dist - $slot, $directBits);
        }

        return $dist + ($this->direct($directBits - 4) << 4) + $this->reverse('align', 0, 4);
    }

    private function decode(int $size): string
    {
        $out = '';
        $state = 0;
        [$rep0, $rep1, $rep2, $rep3] = [0, 0, 0, 0];

        while (strlen($out) < $size) {
            $posState = strlen($out) & 3;
            if ($this->bit('isMatch', ($state << 4) + $posState) === 0) {
                $previous = $out === '' ? 0 : ord($out[strlen($out) - 1]);
                $model = 'lit'.($previous >> 5);
                $symbol = 1;
                if ($state >= 7) {
                    $match = ord($out[strlen($out) - $rep0 - 1]);
                    do {
                        $matchBit = ($match >> 7) & 1;
                        $match <<= 1;
                        $bit = $this->bit($model, ((1 + $matchBit) << 8) + $symbol);
                        $symbol = ($symbol << 1) | $bit;
                        if ($matchBit !== $bit) {
                            break;
                        }
                    } while ($symbol < 0x100);
                }
                while ($symbol < 0x100) {
                    $symbol = ($symbol << 1) | $this->bit($model, $symbol);
                }
                $out .= chr($symbol - 0x100);
                $state = $state < 4 ? 0 : ($state < 10 ? $state - 3 : $state - 6);

                continue;
            }

            if ($this->bit('isRep', $state) === 1) {
                $out !== '' || throw new RuntimeException('rep at start');
                if ($this->bit('isRepG0', $state) === 0) {
                    if ($this->bit('isRep0Long', ($state << 4) + $posState) === 0) {
                        $state = $state < 7 ? 9 : 11;
                        $out .= $out[strlen($out) - $rep0 - 1];

                        continue;
                    }
                } else {
                    if ($this->bit('isRepG1', $state) === 0) {
                        $dist = $rep1;
                    } else {
                        if ($this->bit('isRepG2', $state) === 0) {
                            $dist = $rep2;
                        } else {
                            $dist = $rep3;
                            $rep3 = $rep2;
                        }
                        $rep2 = $rep1;
                    }
                    $rep1 = $rep0;
                    $rep0 = $dist;
                }
                $length = $this->length('rep', $posState);
                $state = $state < 7 ? 8 : 11;
            } else {
                [$rep3, $rep2, $rep1] = [$rep2, $rep1, $rep0];
                $length = $this->length('len', $posState);
                $state = $state < 7 ? 7 : 10;
                $rep0 = $this->distance($length);
                if ($rep0 === 0xFFFFFFFF) {
                    break;
                }
                $rep0 < strlen($out) || throw new RuntimeException('distance beyond the output');
            }

            for ($i = 0, $n = $length + 2; $i < $n && strlen($out) < $size; $i++) {
                $out .= $out[strlen($out) - $rep0 - 1];
            }
        }

        return $out;
    }
}
