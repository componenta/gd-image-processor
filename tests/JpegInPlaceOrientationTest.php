<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Gd\Internal\GdImagePreparer;
use Componenta\Image\Processing\ImageProcessingOptions;

test('orientation three rotates the existing JPEG raster without allocating a replacement', function (int $width, int $height): void {
    $image = imagecreatetruecolor($width, $height);
    for ($y = 0; $y < $height; ++$y) {
        for ($x = 0; $x < $width; ++$x) {
            imagesetpixel($image, $x, $y, imagecolorallocate($image, $x * 23, $y * 29, ($x + $y) * 11));
        }
    }
    $jpeg = EncodedOutput::capture(static fn(): bool => imagejpeg($image, null, 90));
    $decoded = imagecreatefromstring($jpeg);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    $reference = imagerotate($decoded, 180, 0);
    expect($reference)->toBeInstanceOf(GdImage::class);
    expect(GdImagePreparer::orientJpeg($decoded, 3))->toBe($decoded);
    for ($y = 0; $y < $height; ++$y) {
        for ($x = 0; $x < $width; ++$x) {
            expect(imagecolorat($decoded, $x, $y))->toBe(imagecolorat($reference, $x, $y));
        }
    }

    $exif = "Exif\0\0II" . pack('vVvvvVv', 42, 8, 1, 0x112, 3, 1, 3) . "\0\0" . pack('V', 0);
    $oriented = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    $output = (new GdProcessor())->process($oriented, new ImageProcessingOptions('image/jpeg', ['image/jpeg']));
    $expected = EncodedOutput::capture(static fn(): bool => imagejpeg($reference, null, 82));
    expect($output)->toBe($expected);
})->with([[7, 5], [8, 6], [1, 7], [7, 1]]);
