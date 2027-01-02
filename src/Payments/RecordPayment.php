<?php

namespace YSiteKit\Payments;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Throwable;

/**
 * A payment for one record (a deposit, a penalty, a fee): the account, the
 * amount and the variable symbol, as the labels people copy and as the PAY
 * by square QR code - SVG for pages and PDFs, PNG for e-mails (many mail
 * apps don't show SVG). The site keeps its own wording (the note, a summary
 * line, the attachment's name) and builds this with make().
 *
 * make() gives null when there's nothing to pay: the pay-by-square module
 * off, no amount, or an IBAN that isn't one. A QR code that can't be drawn
 * is logged and null, so a page or an e-mail goes out without it.
 */
final class RecordPayment
{
    private ?PayBySquare $code = null;

    private function __construct(
        public readonly string $iban,
        public readonly float $amount,
        public readonly string $variableSymbol,
        public readonly string $note,
        public readonly ?string $beneficiary,
        public readonly ?string $bic,
        public readonly string $currency,
        /** @var array<string, mixed> what the log line names when the QR fails */
        private readonly array $context,
    ) {}

    /** @param  array<string, mixed>  $context */
    public static function make(
        ?string $iban,
        float|int|string|null $amount,
        string|int $variableSymbol,
        string $note = '',
        ?string $beneficiary = null,
        ?string $bic = null,
        string $currency = 'EUR',
        array $context = [],
    ): ?self {
        $iban = strtoupper((string) preg_replace('/[\s-]/', '', (string) $iban));
        $amount = (float) $amount;

        if (! PayBySquare::enabled() || $amount <= 0 || ! PayBySquare::isValidIban($iban)) {
            return null;
        }

        $bic = $bic === null ? null : str_replace(' ', '', $bic);

        return new self(
            iban: $iban,
            amount: $amount,
            variableSymbol: (string) $variableSymbol,
            note: trim((string) preg_replace('/\s+/u', ' ', $note)),
            beneficiary: $beneficiary === '' ? null : $beneficiary,
            bic: $bic === '' ? null : $bic,
            currency: $currency,
            context: $context,
        );
    }

    /** The IBAN in groups of four, as people copy it. */
    public function ibanLabel(): string
    {
        return trim(chunk_split($this->iban, 4, ' '));
    }

    /** "25 €", "25,50 €" - whole amounts without decimals. */
    public function amountLabel(?string $locale = null): string
    {
        $decimals = $this->amount == floor($this->amount) ? 0 : 2;

        // Number::currency() needs ext-intl, maybe missing on shared hosting.
        if (! extension_loaded('intl')) {
            $symbol = $this->currency === 'EUR' ? '€' : $this->currency;

            return number_format($this->amount, $decimals, ',', "\u{00A0}")."\u{00A0}".$symbol;
        }

        return (string) Number::currency($this->amount, $this->currency, $locale ?? app()->getLocale(), $decimals);
    }

    public function code(): PayBySquare
    {
        return $this->code ??= new PayBySquare(
            iban: $this->iban,
            amount: $this->amount,
            currency: $this->currency,
            variableSymbol: $this->variableSymbol,
            note: $this->note === '' ? null : $this->note,
            beneficiary: $this->beneficiary,
            bic: $this->bic,
        );
    }

    /** The QR code as an <svg> (pages, PDFs) - null when it can't be made. */
    public function svg(int $size = 200, int $margin = 0): ?string
    {
        return $this->safely(fn () => $this->code()->svg($size, $margin));
    }

    /** The QR code as PNG bytes (e-mails) - null when it can't be made. */
    public function png(int $size = 300, int $margin = 0): ?string
    {
        return $this->safely(fn () => $this->code()->png($size, $margin));
    }

    /** The e-mail with the QR code as a PNG attachment, when it can be made. */
    public function attachTo(MailMessage $message, string $filename = 'qr-platba.png', int $size = 300, int $margin = 0): MailMessage
    {
        $png = $this->png($size, $margin);

        return $png === null ? $message : $message->attachData($png, $filename, ['mime' => 'image/png']);
    }

    /** @param  callable(): string  $make */
    private function safely(callable $make): ?string
    {
        try {
            return $make();
        } catch (Throwable $e) {
            Log::warning('payment.qr_failed', [...$this->context, 'message' => $e->getMessage()]);

            return null;
        }
    }
}
