<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Gd\Internal\EncodedOutput;

dataset('processing codec matrix', function (): iterable {
    foreach (['jpeg', 'png', 'webp', 'avif', 'bmp'] as $source) {
        foreach (['jpeg', 'png', 'webp', 'avif'] as $target) {
            yield "$source -> $target" => [$source, $target];
        }
    }
});

test('public processor supports the complete native format matrix', function (string $source, string $target): void {
    $sourceMime = 'image/' . $source;
    $targetMime = 'image/' . $target;
    if (!function_exists('image' . $source) || !(new GdProcessor())->supports($sourceMime, $targetMime)) {
        $this->markTestSkipped('Native codec unavailable.');
    }

    $image = imagecreatetruecolor(48, 32);
    imagefilledrectangle($image, 0, 0, 23, 31, imagecolorallocate($image, 200, 50, 20));
    imagefilledrectangle($image, 24, 0, 47, 31, imagecolorallocate($image, 20, 50, 200));
    $raw = EncodedOutput::capture(static fn(): bool => match ($source) {
        'jpeg' => imagejpeg($image, null, 95),
        'png' => imagepng($image, null, 6),
        'webp' => imagewebp($image, null, 95),
        'avif' => imageavif($image, null, 95),
        'bmp' => imagebmp($image),
    });

    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions($targetMime, quality: $target === 'png' ? null : 95, compressionLevel: $target === 'png' ? 6 : null), [$sourceMime]));
    $info = getimagesizefromstring($result);
    expect($info['mime'])->toBe($targetMime);
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([48, 32]);
    $left = imagecolorsforindex($decoded, imagecolorat($decoded, 8, 16));
    $right = imagecolorsforindex($decoded, imagecolorat($decoded, 40, 16));
    expect($left['red'])->toBeGreaterThan($left['blue']);
    expect($right['blue'])->toBeGreaterThan($right['red']);
})->with('processing codec matrix');
