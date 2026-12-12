<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdCodecOptions;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageResize;

it('maps codec defaults to the options of each target format', function (
    int $quality,
    ?int $avifSpeed,
    GdEncodingOptions $expected,
): void {
    $allowedSources = ['image/gif', 'image/png'];
    $options = GdCodecOptions::create($allowedSources, $expected->targetMimeType, $quality, $avifSpeed);

    expect($options?->encodingOptions)->toEqual($expected)
        ->and($options?->allowedSourceMimeTypes)->toBe($allowedSources);
})->with([
    'PNG compression level' => [4, null, new GdEncodingOptions('image/png', compressionLevel: 4)],
    'JPEG quality' => [72, null, new GdEncodingOptions('image/jpeg', quality: 72)],
    'WebP quality' => [65, null, new GdEncodingOptions('image/webp', quality: 65)],
    'AVIF quality and speed' => [50, 7, new GdEncodingOptions('image/avif', quality: 50, avifSpeed: 7)],
]);

it('forwards explicit encoding options and geometry', function (): void {
    $encoding = new GdEncodingOptions('image/webp', lossless: true);
    $geometry = new ImageGeometryOptions(resize: ImageResize::exact(6, 4));
    $options = GdCodecOptions::create(['image/png'], 'image/webp', 75, encodingOptions: $encoding, geometry: $geometry);

    expect($options?->encodingOptions)->toBe($encoding)
        ->and($options?->geometry)->toBe($geometry);
});

it('declines encoding options for another target format', function (): void {
    $encoding = new GdEncodingOptions('image/png', compressionLevel: 4);

    expect(GdCodecOptions::create(['image/png'], 'image/webp', 75, encodingOptions: $encoding))->toBeNull();
});
