<?php

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use YSiteKit\Payments\RecordPayment;

beforeEach(fn () => config(['y-site-kit.modules' => ['pay-by-square']]));

it('is null with nothing to pay: module off, no amount, a wrong IBAN', function () {
    expect(RecordPayment::make('SK9611000000002918599669', 0, 1))->toBeNull()
        ->and(RecordPayment::make('SK0011000000002918599669', 10, 1))->toBeNull()
        ->and(RecordPayment::make(null, 10, 1))->toBeNull();

    config(['y-site-kit.modules' => []]);
    expect(RecordPayment::make('SK9611000000002918599669', 10, 1))->toBeNull();
});

it('cleans the input and labels the IBAN and the amount', function () {
    $payment = RecordPayment::make('sk96 1100-0000 0029 1859 9669', '25', 42, "Kaucia\n 01.05. ", 'Firma', ' TATR SKBX ');

    expect($payment->iban)->toBe('SK9611000000002918599669')
        ->and($payment->ibanLabel())->toBe('SK96 1100 0000 0029 1859 9669')
        ->and($payment->variableSymbol)->toBe('42')
        ->and($payment->note)->toBe('Kaucia 01.05.')
        ->and($payment->bic)->toBe('TATRSKBX')
        ->and($payment->amountLabel('sk'))->toContain('25')->toContain('€')->not->toContain(',')
        ->and(RecordPayment::make('SK9611000000002918599669', 25.5, 1)->amountLabel('sk'))->toContain('25,50');
});

it('draws the QR as SVG and PNG and attaches the PNG to an e-mail', function () {
    $payment = RecordPayment::make('SK9611000000002918599669', 10, 7, 'Penalta');

    expect($payment->code()->variableSymbol)->toBe('7')
        ->and($payment->svg(150, margin: 10))->toStartWith('<svg')->toContain('width="170"');

    if (extension_loaded('gd')) {
        $message = $payment->attachTo(new MailMessage, 'penalta-qr.png');
        expect($message->rawAttachments)->toHaveCount(1)
            ->and($message->rawAttachments[0]['name'])->toBe('penalta-qr.png');
    }
});

it('logs a QR that cannot be drawn and gives null, with the site\'s context', function () {
    Log::spy();
    $payment = RecordPayment::make('SK9611000000002918599669', 10, 7, context: ['penalty' => 7]);
    $safely = (new ReflectionMethod($payment, 'safely'))->getClosure($payment);

    expect($safely(fn () => throw new RuntimeException('no GD')))->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => $message === 'payment.qr_failed' && $context['penalty'] === 7 && $context['message'] === 'no GD');
});
