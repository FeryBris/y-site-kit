<?php

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\View;
use YSiteKit\Payments\LzmaEncoder;
use YSiteKit\Payments\PayBySquare;
use YSiteKit\Tests\Fixtures\LzmaDecoder;

function base32hexDecode(string $text): string
{
    $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUV';
    [$buffer, $bits, $out] = [0, 0, ''];
    foreach (str_split($text) as $char) {
        $buffer = (($buffer << 5) | strpos($alphabet, $char)) & 0xFFFFFF;
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $out .= chr(($buffer >> $bits) & 0xFF);
        }
    }

    return $out;
}

/** @return array{header: string, length: int, text: string} a QR string read back */
function readPayBySquare(string $qr): array
{
    $binary = base32hexDecode($qr);
    $length = unpack('v', substr($binary, 2, 2))[1];
    $data = LzmaDecoder::decompress(substr($binary, 4), $length);
    expect(unpack('V', substr($data, 0, 4))[1])->toBe(crc32(substr($data, 4)));

    return ['header' => bin2hex(substr($binary, 0, 2)), 'length' => $length, 'text' => substr($data, 4)];
}

// The reference implementation's QR strings (xseman/bysquare, testdata) and the same payments here.
dataset('reference', [
    'valid payment order (1.2.0)' => [
        '0804O0002G0L2UES834BQT9SQJQA9M5QGN1AHN4VO0KB6MVM9RPGR6APCGPRILE5PJ8VTQ52RPSLT6TCJVVC4BMR03J4998N393G7940TB936AFDVVVQCKA000',
        fn () => new PayBySquare(iban: 'SK9611000000002918599669', amount: 100.0, variableSymbol: '123', beneficiary: 'John Doe', invoiceId: 'test-001'),
    ],
    'minimal payment (1.2.0)' => [
        '0803S000AEA01HI09C61MD83RS9AB43FTIIREEV3NNEUCT780607SJAN6QP2FF7UIRV2H6CD38GPEJT12S3VQRCD950QLVVH9US00',
        fn () => new PayBySquare(iban: 'SK96 1100 0000 0029 1859 9669', beneficiary: 'John Doe'),
    ],
    'decode case (1.0.0)' => [
        '0004I0006UC5LT8E21H3IC1K9R40P82GJL22NTU0586BBEOEKDMQSVUUBAOP1C0FFE14UJA1F1LJMV0FONE35J05TRC77FTIMV87NKNANNOFJB684000',
        fn () => new PayBySquare(iban: 'SK4523585719461382368397', amount: 25.30, beneficiary: 'John Doe', invoiceId: '2015001'),
    ],
]);

it('serializes a payment exactly as the reference implementation', function (string $reference, Closure $payment) {
    $qr = $payment();
    $read = readPayBySquare($reference);

    expect($qr->serialize())->toBe($read['text']);

    // 1.2.0: the same header and length; the body is LZMA all the same.
    $own = readPayBySquare($qr->payload());
    expect($own['text'])->toBe($read['text'])
        ->and($own['length'])->toBe($read['length']);
    if ($read['header'] === '0200') {
        expect($own['header'])->toBe('0200')
            ->and(substr($qr->payload(), 0, 2))->toBe(substr($reference, 0, 2));
    }
})->with('reference');

it('takes the diacritics off, keeps the fields in their places, and checks what it is given', function () {
    $qr = new PayBySquare(
        iban: 'sk27 3854 5237 5379 4827 3958', amount: 45.55, variableSymbol: '2026001', note: "Príspevok\tna kávu",
        beneficiary: 'Ján Kováč', dueDate: new DateTimeImmutable('2027-01-15'), bic: 'tatrskbx',
        constantSymbol: '0308', beneficiaryStreet: 'Štúrova 27', beneficiaryCity: 'Košice',
    );

    expect(explode("\t", $qr->serialize()))->toBe([
        '', '1', '1', '45.55', 'EUR', '20270115', '2026001', '0308', '', '', 'Prispevok na kavu', '1',
        'SK2738545237537948273958', 'TATRSKBX', '0', '0', 'Jan Kovac', 'Sturova 27', 'Kosice',
    ]);

    expect(fn () => new PayBySquare(iban: 'SK9611000000002918599668'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PayBySquare(iban: 'SK9611000000002918599669', variableSymbol: '12a'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PayBySquare(iban: 'SK9611000000002918599669', currency: 'eur'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PayBySquare(iban: 'SK9611000000002918599669', amount: -1))->toThrow(InvalidArgumentException::class)
        ->and(PayBySquare::isValidIban('CZ6508000000192000145399'))->toBeTrue()
        ->and(PayBySquare::isValidIban('AT611904300234573201'))->toBeTrue();
});

it('names the beneficiary from the config, else the app, when none is given', function () {
    config(['app.name' => 'Terapia hrou']);
    expect(explode("\t", (new PayBySquare(iban: 'SK9611000000002918599669'))->serialize())[16])->toBe('Terapia hrou');

    config(['y-site-kit.pay_by_square.beneficiary' => 'Občianske združenie']);
    expect(explode("\t", (new PayBySquare(iban: 'SK9611000000002918599669'))->serialize())[16])->toBe('Obcianske zdruzenie');
});

it('writes an LZMA stream liblzma reads too', function () {
    $python = Process::run(['python3', '-c', 'import lzma']);
    if (! $python->successful()) {
        $this->markTestSkipped('No python3 with lzma here.');
    }

    $data = PayBySquare::checksummed((new PayBySquare(iban: 'SK9611000000002918599669', amount: 12.5, note: 'Členský príspevok 2027'))->serialize());
    $script = 'import lzma,sys,struct; d=sys.stdin.buffer.read(); n=int(sys.argv[1]); '
        .'sys.stdout.buffer.write(lzma.LZMADecompressor(format=lzma.FORMAT_ALONE).decompress(bytes([0x5D])+struct.pack("<I",131072)+struct.pack("<Q",n)+d))';
    $result = Process::input(LzmaEncoder::compress($data))->run(['python3', '-I', '-c', $script, (string) strlen($data)]);

    expect($result->successful())->toBeTrue()
        ->and($result->output())->toBe($data);
});

it('renders the QR as SVG, in Blade, as PNG and as a data URI', function () {
    config(['y-site-kit.modules' => ['pay-by-square']]);
    $qr = new PayBySquare(iban: 'SK9611000000002918599669', amount: 10, beneficiary: 'X');

    expect($qr->svg(150))->toStartWith('<svg')->toContain('width="150"')
        ->and(Blade::render('<div>{{ $qr }}</div>', ['qr' => $qr]))->toStartWith('<div><svg')
        ->and($qr->dataUri())->toStartWith('data:image/svg+xml;base64,');
    if (extension_loaded('gd')) {
        expect(substr($qr->png(), 0, 8))->toBe("\x89PNG\r\n\x1a\n");
    }
});

it('puts a white margin around the QR when asked', function () {
    config(['y-site-kit.modules' => ['pay-by-square']]);
    $qr = new PayBySquare(iban: 'SK9611000000002918599669', amount: 10, beneficiary: 'X');

    expect($qr->svg(150))->toContain('width="150"')
        ->and($qr->svg(150, margin: 10))->toContain('width="170"');
    if (extension_loaded('gd')) {
        expect(getimagesizefromstring($qr->png(150, margin: 10))[0])->toBe(170);
    }
});

it('is a switch: off by default, Blade prints nothing then; on with the pay-by-square module', function () {
    $qr = new PayBySquare(iban: 'SK9611000000002918599669', amount: 10, beneficiary: 'X');

    expect(PayBySquare::enabled())->toBeFalse()
        ->and(Blade::render('<div>{{ $qr }}</div>', ['qr' => $qr]))->toBe('<div></div>');

    config(['y-site-kit.modules' => ['pay-by-square']]);

    expect(PayBySquare::enabled())->toBeTrue()
        ->and(Blade::render('<div>{{ $qr }}</div>', ['qr' => $qr]))->toStartWith('<div><svg');
});

it('puts the QR code at the end of an e-mail, with the site\'s caption, and nothing without one', function () {
    config(['y-site-kit.modules' => ['pay-by-square']]);
    View::addLocation(__DIR__.'/../Fixtures/views');
    $qr = new PayBySquare(iban: 'SK9611000000002918599669', amount: 25.3, variableSymbol: '2026001', beneficiary: 'John Doe');

    $message = PayBySquare::addToMail((new MailMessage)->markdown('pay-by-square-mail'), $qr);
    expect($message->viewData['payBySquare'])->toStartWith("\x89PNG");

    $html = (string) $message->render();
    expect($html)->toContain('<img src="data:image/png;base64,'.base64_encode($message->viewData['payBySquare']).'" width="180" height="180" alt="PAY by square"')
        ->not->toContain('margin-top: 8px;">');

    $message->viewData['caption'] = 'Naskenujte v banke';
    expect((string) $message->render())->toMatch('~<p style="[^"]*margin-top: 8px;">Naskenujte v banke</p>~')
        ->and((string) app(Markdown::class)->renderText('pay-by-square-mail', $message->data()))->not->toContain('PAY by square');

    $none = PayBySquare::addToMail((new MailMessage)->markdown('pay-by-square-mail'), null);
    expect($none->viewData)->not->toHaveKey('payBySquare')
        ->and((string) $none->render())->not->toContain('PAY by square');
});

it('keeps the site\'s mail components first, the kit\'s after them', function () {
    $paths = config('mail.markdown.paths');

    expect($paths[0])->toBe(resource_path('views/vendor/mail'))
        ->and(end($paths))->toEndWith('resources/views/mail-components');
});
