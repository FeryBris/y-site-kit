<?php

namespace YSiteKit\Payments;

/**
 * A raw LZMA1 stream (lc=3, lp=0, pb=2, no header, no end marker) the way
 * the bysquare standard carries it - every byte coded as a literal with
 * LZMA's adaptive range coder. Any LZMA decoder reads it; it's a little
 * longer than a full encoder's output (no back-references), which a QR of
 * a payment's hundred-odd bytes doesn't notice, and it needs no xz binary
 * or extension.
 */
final class LzmaEncoder
{
    private const LC = 3;

    private const PB_MASK = 3;

    private const PROB_INIT = 1024;

    private int $low = 0;

    private int $range = 0xFFFFFFFF;

    private int $cache = 0;

    private int $cacheSize = 1;

    private string $out = '';

    /** @var array<int, int> */
    private array $isMatch = [];

    /** @var array<int, int> */
    private array $literal = [];

    public static function compress(string $data): string
    {
        return (new self)->encode($data);
    }

    private function encode(string $data): string
    {
        $previous = 0;
        $length = strlen($data);

        for ($pos = 0; $pos < $length; $pos++) {
            $byte = ord($data[$pos]);
            // Only literals: the state stays 0, the match flag is always 0.
            $this->bit($this->isMatch, $pos & self::PB_MASK, 0);

            $base = 0x300 * ($previous >> (8 - self::LC));
            $symbol = 1;
            for ($i = 7; $i >= 0; $i--) {
                $bit = ($byte >> $i) & 1;
                $this->bit($this->literal, $base + $symbol, $bit);
                $symbol = ($symbol << 1) | $bit;
            }
            $previous = $byte;
        }

        for ($i = 0; $i < 5; $i++) {
            $this->shiftLow();
        }

        return $this->out;
    }

    /** @param  array<int, int>  $probs */
    private function bit(array &$probs, int $index, int $bit): void
    {
        $prob = $probs[$index] ?? self::PROB_INIT;
        $bound = ($this->range >> 11) * $prob;

        if ($bit === 0) {
            $this->range = $bound;
            $probs[$index] = $prob + ((2048 - $prob) >> 5);
        } else {
            $this->low += $bound;
            $this->range -= $bound;
            $probs[$index] = $prob - ($prob >> 5);
        }

        while ($this->range < 0x1000000) {
            $this->range = ($this->range << 8) & 0xFFFFFFFF;
            $this->shiftLow();
        }
    }

    private function shiftLow(): void
    {
        if ($this->low < 0xFF000000 || $this->low > 0xFFFFFFFF) {
            $carry = $this->low >> 32;
            $temp = $this->cache;
            do {
                $this->out .= chr(($temp + $carry) & 0xFF);
                $temp = 0xFF;
            } while (--$this->cacheSize !== 0);
            $this->cache = ($this->low >> 24) & 0xFF;
        }
        $this->cacheSize++;
        $this->low = ($this->low & 0x00FFFFFF) << 8;
    }
}
