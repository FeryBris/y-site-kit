<?php

use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\PngEncoder;
use YSiteKit\Media\ImageProcessor;

beforeEach(function () {
    Storage::fake('public');

    // 400 x 200: red on the left half, blue on the right.
    $image = imagecreatetruecolor(400, 200);
    imagefilledrectangle($image, 0, 0, 199, 199, imagecolorallocate($image, 255, 0, 0));
    imagefilledrectangle($image, 200, 0, 399, 199, imagecolorallocate($image, 0, 0, 255));
    $this->source = tempnam(sys_get_temp_dir(), 'focal').'.png';
    imagepng($image, $this->source);
});

afterEach(fn () => @unlink($this->source));

/** @return array{0: array{width: int, height: int}, 1: GdImage} */
function processedPng(string $source, array $options): array
{
    $size = app(ImageProcessor::class)->process(source: $source, destination: 'processed.png', options: $options, encoder: new PngEncoder);

    return [$size, imagecreatefromstring(Storage::disk('public')->get('processed.png'))];
}

/** @return array{0: int, 1: int, 2: int} red, green, blue */
function pixel(GdImage $image, int $x, int $y): array
{
    $rgb = imagecolorat($image, $x, $y);

    return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
}

it('crops a square around the focal point, centred without one', function () {
    $square = ['width' => 100, 'height' => 100, 'fit' => true, 'allow_upscale' => false];

    [$size, $left] = processedPng($this->source, [...$square, 'focal_x' => 0, 'focal_y' => 50]);
    expect($size)->toBe(['width' => 100, 'height' => 100])
        ->and(pixel($left, 50, 50))->toBe([255, 0, 0]);

    [, $right] = processedPng($this->source, [...$square, 'focal_x' => 100, 'focal_y' => 50]);
    expect(pixel($right, 50, 50))->toBe([0, 0, 255]);

    // Centred: the border between the halves runs down the middle.
    [$size, $centred] = processedPng($this->source, $square);
    expect($size)->toBe(['width' => 100, 'height' => 100])
        ->and(pixel($centred, 10, 50))->toBe([255, 0, 0])
        ->and(pixel($centred, 90, 50))->toBe([0, 0, 255]);
});

it('turns an image grey', function () {
    [, $grey] = processedPng($this->source, ['width' => 100, 'height' => 50, 'greyscale' => true]);

    [$red, $green, $blue] = pixel($grey, 10, 10);
    expect($red)->toBe($green)->toBe($blue);
});
