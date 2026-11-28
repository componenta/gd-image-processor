<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\RgbColor;

test('opaque RGB input produces the same JPEG as the previous flattening path', function (string $sourceMime): void {
    $processor = new GdProcessor();
    if (!$processor->supports($sourceMime, 'image/jpeg')) {
        $this->markTestSkipped('Native codec unavailable.');
    }
    $source = imagecreatetruecolor(64, 32);
    imagefilledrectangle($source, 0, 0, 31, 31, imagecolorallocate($source, 230, 20, 60));
    imagefilledrectangle($source, 32, 0, 63, 31, imagecolorallocate($source, 30, 200, 70));
    $raw = EncodedOutput::capture(static fn(): bool => $sourceMime === 'image/png' ? imagepng($source) : imagebmp($source));
    if ($sourceMime === 'image/png') {
        expect(ord($raw[25]))->toBe(2);
    }
    $decoded = imagecreatefromstring($raw);
    $canvas = imagecreatetruecolor(64, 32);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 10, 20, 30));
    imagecopy($canvas, $decoded, 0, 0, 0, 0, 64, 32);
    $reference = EncodedOutput::capture(static fn(): bool => imagejpeg($canvas, null, 82));
    $output = $processor->process($raw, new ImageProcessingOptions(
        new GdEncodingOptions('image/jpeg', quality: 82, jpegBackground: new RgbColor(10, 20, 30)),
        [$sourceMime],
    ));
    expect($output)->toBe($reference);
})->with(['image/png', 'image/bmp']);

test('RGB PNG with a color key still composites transparency onto the requested background', function (): void {
    $source = imagecreatetruecolor(32, 16);
    $key = imagecolorallocate($source, 255, 0, 0);
    imagefill($source, 0, 0, $key);
    imagecolortransparent($source, $key);
    imagesavealpha($source, false);
    $raw = EncodedOutput::capture(static fn(): bool => imagepng($source));
    expect(ord($raw[25]))->toBe(2);
    $output = (new GdProcessor())->process($raw, new ImageProcessingOptions(
        new GdEncodingOptions('image/jpeg', quality: 100, jpegBackground: new RgbColor(20, 180, 40)),
        ['image/png'],
    ));
    $decoded = imagecreatefromstring($output);
    $color = imagecolorsforindex($decoded, imagecolorat($decoded, 8, 8));
    expect($color['red'])->toBeLessThan(40);
    expect($color['green'])->toBeGreaterThan(160);
    expect($color['blue'])->toBeLessThan(60);
});
