<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\EncodedImageStructure;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Gd\Internal\GdImageFormat;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingOptions;

test('native output envelopes are complete and truncated output is rejected', function (GdImageFormat $target): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/png', $target->value)) {
        $this->markTestSkipped('Native codec unavailable.');
    }
    $image = imagecreatetruecolor(24, 16);
    imagefilledrectangle($image, 0, 0, 11, 15, imagecolorallocate($image, 220, 40, 30));
    $raw = EncodedOutput::capture(static fn(): bool => imagepng($image));
    $encoded = $processor->process($raw, new ImageProcessingOptions($target->value, ['image/png']));
    EncodedImageStructure::assertComplete($encoded, $target);
    expect(fn() => EncodedImageStructure::assertComplete(substr($encoded, 0, -1), $target))
        ->toThrow(ImageProcessingException::class);
})->with([GdImageFormat::Jpeg, GdImageFormat::Png, GdImageFormat::Webp, GdImageFormat::Avif]);

test('an AVIF output with metadata but without image data is incomplete', function (): void {
    $box = static fn(string $type, string $payload): string => pack('N', strlen($payload) + 8) . $type . $payload;
    $encoded = $box('ftyp', 'avif' . pack('N', 0) . 'avif') . $box('meta', pack('N', 0));
    expect(fn() => EncodedImageStructure::assertComplete($encoded, GdImageFormat::Avif))
        ->toThrow(ImageProcessingException::class, 'missing its metadata or image data');
});

test('output validation rejects a missing WebP envelope and an unsupported BMP encoder', function (): void {
    expect(fn () => EncodedImageStructure::assertComplete('RIFF', GdImageFormat::Webp))
        ->toThrow(ImageProcessingException::class, 'Encoded WebP does not match its declared size.');
    expect(fn () => EncodedImageStructure::assertComplete('BM', GdImageFormat::Bmp))
        ->toThrow(ImageProcessingException::class, 'Unsupported encoding format.');
});
