<?php

namespace YSiteKit\Payments;

use DateTimeInterface;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use YSiteKit\Modules;

/**
 * A Slovak PAY by square payment QR code (the bysquare standard, version
 * 1.2.0): one payment order - IBAN, amount, currency, variable symbol,
 * note, the beneficiary - serialized with tabs, a CRC32 in front, LZMA
 * compressed (LzmaEncoder), behind the 2-byte header and the length, in
 * base32hex. A banking app's "pay by QR" reads it.
 *
 *     $qr = new PayBySquare(iban: 'SK96 1100 0000 0029 1859 9669', amount: 25.30, variableSymbol: '2026001', note: 'Faktura 2026001');
 *     $qr->payload();  // the QR's text
 *     $qr->svg(180);   // an <svg> string (a PDF, a page); {{ $qr }} in Blade prints it
 *     $qr->png(300);   // PNG bytes (e-mails: many mail apps don't show SVG)
 *     PayBySquare::addToMail($message, $qr);  // the QR code at the end of an e-mail
 *
 * Diacritics are taken off the texts (banking apps mangle them), as the
 * reference implementation does. The beneficiary's name is required by
 * 1.2.0: `pay_by_square.beneficiary`, else the app's name, when none is given.
 */
final class PayBySquare implements Htmlable
{
    public const VERSION = 2; // 1.2.0

    public readonly string $iban;

    public function __construct(
        string $iban,
        public readonly ?float $amount = null,
        public readonly string $currency = 'EUR',
        public readonly ?string $variableSymbol = null,
        public readonly ?string $note = null,
        public readonly ?string $beneficiary = null,
        public readonly ?DateTimeInterface $dueDate = null,
        public readonly ?string $bic = null,
        public readonly ?string $constantSymbol = null,
        public readonly ?string $specificSymbol = null,
        public readonly ?string $beneficiaryStreet = null,
        public readonly ?string $beneficiaryCity = null,
        public readonly ?string $invoiceId = null,
    ) {
        $this->iban = strtoupper((string) preg_replace('/[\s-]/', '', $iban));

        self::isValidIban($this->iban) || throw new InvalidArgumentException("Not a valid IBAN: {$iban}");
        $amount === null || ($amount >= 0 && $amount < 1e12) || throw new InvalidArgumentException('The amount is out of range.');
        preg_match('/^[A-Z]{3}$/', $currency) || throw new InvalidArgumentException("Not a currency code: {$currency}");
        foreach (['variableSymbol' => 10, 'constantSymbol' => 4, 'specificSymbol' => 10] as $field => $digits) {
            $this->{$field} === null || preg_match('/^\d{1,'.$digits.'}$/', $this->{$field}) || throw new InvalidArgumentException("The {$field} must be up to {$digits} digits.");
        }
        $bic === null || preg_match('/^[A-Z0-9]{8}([A-Z0-9]{3})?$/', strtoupper($bic)) || throw new InvalidArgumentException("Not a BIC: {$bic}");
    }

    /** The site shows payment QR codes: the 'pay-by-square' module is on. */
    public static function enabled(): bool
    {
        return Modules::enabled(Modules::PAY_BY_SQUARE);
    }

    /** The tab-separated fields (Pay, table 15 of the standard), before the checksum. */
    public function serialize(): string
    {
        $text = fn (?string $value, int $max) => $value === null || $value === '' ? '' : mb_substr(str_replace("\t", ' ', Str::ascii($value)), 0, $max);
        $beneficiary = $this->beneficiary ?: (config('y-site-kit.pay_by_square.beneficiary') ?: (string) config('app.name'));

        return implode("\t", [
            $text($this->invoiceId, 10),
            '1',                                         // payments
            '1',                                         // a payment order
            self::amount($this->amount),
            $this->currency,
            $this->dueDate?->format('Ymd') ?? '',
            $this->variableSymbol ?? '',
            $this->constantSymbol ?? '',
            $this->specificSymbol ?? '',
            '',                                          // originator's reference
            $text($this->note, 140),
            '1',                                         // bank accounts
            $this->iban,
            strtoupper((string) $this->bic),
            '0',                                         // no standing order
            '0',                                         // no direct debit
            $text($beneficiary, 70),
            $text($this->beneficiaryStreet, 70),
            $text($this->beneficiaryCity, 70),
        ]);
    }

    /** The QR code's text. */
    public function payload(): string
    {
        $data = self::checksummed($this->serialize());
        strlen($data) < 65536 || throw new InvalidArgumentException('The payment is too long for a QR code.');

        // bysquare type 0, version, document type 0, reserved 0; the length little-endian.
        $binary = chr((0 << 4) | self::VERSION).chr(0).pack('v', strlen($data)).LzmaEncoder::compress($data);

        return self::base32hex($binary);
    }

    /** The QR code as an <svg> element (no XML declaration), $size px wide; $margin px of white around it. */
    public function svg(int $size = 200, int $margin = 0): string
    {
        return $this->build(new SvgWriter, $size, $margin, [SvgWriter::WRITER_OPTION_EXCLUDE_XML_DECLARATION => true]);
    }

    /** The QR code as PNG bytes (needs the GD extension); $margin px of white around it. */
    public function png(int $size = 300, int $margin = 0): string
    {
        return $this->build(new PngWriter, $size, $margin);
    }

    /** A data: URI for an <img> - the SVG, or the PNG for e-mails. */
    public function dataUri(int $size = 200, bool $png = false, int $margin = 0): string
    {
        return $png
            ? 'data:image/png;base64,'.base64_encode($this->png($size, $margin))
            : 'data:image/svg+xml;base64,'.base64_encode($this->svg($size, $margin));
    }

    /**
     * An e-mail with the QR code at its end, when there is one: the PNG as
     * the view's `payBySquare`, which the site's mail template prints with
     * the kit's mail component inside an isset($payBySquare) -
     * <x-mail::pay-by-square :png="$payBySquare" :message="$message ?? null" />
     * (embedded: mail apps block data: images; `caption` adds a line under it).
     */
    public static function addToMail(MailMessage $message, ?self $qr, int $size = 360): MailMessage
    {
        if ($qr) {
            $message->viewData['payBySquare'] = $qr->png($size);
        }

        return $message;
    }

    /** {{ $qr }} in Blade: the SVG, or nothing while the module is off. */
    public function toHtml(): string
    {
        if (! self::enabled()) {
            return '';
        }

        return $this->svg((int) config('y-site-kit.pay_by_square.size', 200));
    }

    /** The CRC32 (little-endian) in front of the UTF-8 text. */
    public static function checksummed(string $serialized): string
    {
        return pack('V', crc32($serialized)).$serialized;
    }

    public static function base32hex(string $binary): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUV';
        $out = '';
        $buffer = 0;
        $bits = 0;
        foreach (str_split($binary) as $char) {
            $buffer = (($buffer << 8) | ord($char)) & 0xFFFF;
            $bits += 8;
            while ($bits >= 5) {
                $bits -= 5;
                $out .= $alphabet[($buffer >> $bits) & 31];
            }
        }
        if ($bits > 0) {
            $out .= $alphabet[($buffer << (5 - $bits)) & 31];
        }

        return $out;
    }

    /** ISO 13616: two letters, two check digits, mod 97 = 1. */
    public static function isValidIban(string $iban): bool
    {
        if (! preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/', $iban)) {
            return false;
        }

        $digits = '';
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $char) {
            $digits .= ctype_alpha($char) ? (string) (ord($char) - 55) : $char;
        }
        $remainder = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $remainder = (int) ($remainder.$chunk) % 97;
        }

        return $remainder === 1;
    }

    /** 25.3, 100 - the shortest form; none or 0: empty (the payer fills it in). */
    private static function amount(?float $amount): string
    {
        if ($amount === null || round($amount, 2) == 0) {
            return '';
        }

        return rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.');
    }

    private function build(object $writer, int $size, int $margin = 0, array $options = []): string
    {
        $payload = $this->payload();

        // endroid/qr-code 6 takes the options in the constructor; 5 (PHP 8.3 hosts) is fluent.
        $builder = method_exists(Builder::class, 'create')
            ? Builder::create()->writer($writer)->writerOptions($options)->data($payload)->size($size)->margin($margin)->errorCorrectionLevel(ErrorCorrectionLevel::Medium)
            : new Builder(writer: $writer, writerOptions: $options, data: $payload, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: $size, margin: $margin);

        return $builder->build()->getString();
    }
}
