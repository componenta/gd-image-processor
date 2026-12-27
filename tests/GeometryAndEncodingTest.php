<?php

declare(strict_types=1);

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageCrop;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageResize;
use Componenta\Image\Processing\RgbColor;
use Componenta\Image\Gd\Internal\EncodedOutput;

function geometryFixture(): string
{
    $image = imagecreatetruecolor(24, 16);
    imagefilledrectangle($image, 0, 0, 7, 15, imagecolorallocate($image, 220, 30, 20));
    imagefilledrectangle($image, 8, 0, 15, 15, imagecolorallocate($image, 20, 220, 30));
    imagefilledrectangle($image, 16, 0, 23, 15, imagecolorallocate($image, 30, 20, 220));
    return EncodedOutput::capture(static fn(): bool => imagepng($image));
}

function geometryPng(string $raw, ImageGeometryOptions $geometry, ?ImageProcessingLimits $limits = null): GdImage
{
    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: $geometry), $limits ?? new ImageProcessingLimits());
    $image = imagecreatefromstring($result);
    expect($image)->toBeInstanceOf(GdImage::class);
    return $image;
}

test('fit preserves aspect ratio and never enlarges by default', function (): void {
    $raw = geometryFixture();
    $fitted = geometryPng($raw, new ImageGeometryOptions(resize: ImageResize::fit(12, 12)));
    expect([imagesx($fitted), imagesy($fitted)])->toBe([12, 8]);
    $fitted = geometryPng($raw, new ImageGeometryOptions(resize: ImageResize::fit(100, 100)));
    expect([imagesx($fitted), imagesy($fitted)])->toBe([24, 16]);
    $up = geometryPng($raw, new ImageGeometryOptions(resize: ImageResize::fit(48, 48, allowUpscale: true)));
    expect([imagesx($up), imagesy($up)])->toBe([48, 32]);
});

test('crop retains exact pixels and composes with resize', function (): void {
    $raw = geometryFixture();
    $cropped = geometryPng($raw, new ImageGeometryOptions(crop: new ImageCrop(8, 2, 8, 12)));
    expect([imagesx($cropped), imagesy($cropped)])->toBe([8, 12]);
    expect(imagecolorat($cropped, 4, 5) & 0xffffff)->toBe((20 << 16) | (220 << 8) | 30);

    $combined = geometryPng($raw, new ImageGeometryOptions(crop: new ImageCrop(8, 0, 8, 16), resize: ImageResize::exact(4, 8)));
    expect([imagesx($combined), imagesy($combined)])->toBe([4, 8]);
    expect(imagecolorat($combined, 2, 4) & 0xffffff)->toBe((20 << 16) | (220 << 8) | 30);
});

test('cover uses the central rectangle and exact requested dimensions', function (): void {
    $covered = geometryPng(geometryFixture(), new ImageGeometryOptions(resize: ImageResize::cover(8, 8)));
    expect([imagesx($covered), imagesy($covered)])->toBe([8, 8]);
    expect(imagecolorat($covered, 4, 4) & 0xffffff)->toBe((20 << 16) | (220 << 8) | 30);
    $stretched = geometryPng(geometryFixture(), new ImageGeometryOptions(resize: ImageResize::exact(12, 12)));
    expect([imagesx($stretched), imagesy($stretched)])->toBe([12, 12]);
});

test('identity geometry preserves the normal encoding path', function (): void {
    $raw = geometryFixture();
    $normal = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png']));
    $same = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(
        crop: new ImageCrop(0, 0, 24, 16), resize: ImageResize::fit(100, 100),
    )));
    expect($same)->toBe($normal);
});

test('crop and resize limits fail before a large native allocation', function (): void {
    $raw = geometryFixture();
    foreach ([
        new ImageGeometryOptions(crop: new ImageCrop(20, 0, 8, 8)),
        new ImageGeometryOptions(crop: new ImageCrop(PHP_INT_MAX, 0, 1, 1)),
        new ImageGeometryOptions(resize: ImageResize::exact(PHP_INT_MAX, 1)),
        new ImageGeometryOptions(resize: ImageResize::fit(PHP_INT_MAX, PHP_INT_MAX, true)),
        new ImageGeometryOptions(resize: ImageResize::cover(100, 100)),
        new ImageGeometryOptions(resize: ImageResize::exact(48, 32, false)),
    ] as $geometry) {
        expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: $geometry)))
            ->toThrow(ImageProcessingException::class);
    }
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::exact(40, 20))), new ImageProcessingLimits(maxWidth: 30)))
        ->toThrow(ImageProcessingException::class, 'Resized image dimensions');
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::exact(20, 20))), new ImageProcessingLimits(maxPixels: 390)))
        ->toThrow(ImageProcessingException::class, 'Resized image dimensions');
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::fit(2, 2))), new ImageProcessingLimits(maxWidth: 12)))
        ->toThrow(ImageProcessingException::class, 'Image dimensions');
});

test('geometry operates in oriented coordinates', function (): void {
    $image = imagecreatetruecolor(24, 16);
    imagefilledrectangle($image, 0, 0, 23, 7, imagecolorallocate($image, 230, 20, 10));
    imagefilledrectangle($image, 0, 8, 23, 15, imagecolorallocate($image, 20, 40, 230));
    $jpeg = EncodedOutput::capture(static fn(): bool => imagejpeg($image, null, 100));
    $exif = "Exif\0\0II" . pack('vVvvvVv', 42, 8, 1, 0x112, 3, 1, 6) . "\0\0" . pack('V', 0);
    $raw = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/jpeg'], geometry: new ImageGeometryOptions(
        crop: new ImageCrop(0, 0, 8, 24),
    )));
    $decoded = imagecreatefromstring($result);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([8, 24]);
    $pixel = imagecolorsforindex($decoded, imagecolorat($decoded, 4, 12));
    expect($pixel['blue'])->toBeGreaterThan(180);
    expect($pixel['red'])->toBeLessThan(60);
});

function geometryAlphaFixture(string $kind): string
{
    $image = $kind === 'palette' ? imagecreate(24, 8) : imagecreatetruecolor(24, 8);
    imagealphablending($image, false);
    if ($kind === 'key') {
        $clear = imagecolorallocate($image, 230, 20, 30);
        $middle = imagecolorallocate($image, 20, 230, 30);
        $opaque = imagecolorallocate($image, 20, 30, 230);
        imagecolortransparent($image, $clear);
        imagesavealpha($image, false);
    } else {
        $clear = imagecolorallocatealpha($image, 230, 20, 30, 127);
        $middle = imagecolorallocatealpha($image, 20, 230, 30, 64);
        $opaque = imagecolorallocatealpha($image, 20, 30, 230, 0);
        imagesavealpha($image, true);
    }
    imagefilledrectangle($image, 0, 0, 7, 7, $clear);
    imagefilledrectangle($image, 8, 0, 15, 7, $middle);
    imagefilledrectangle($image, 16, 0, 23, 7, $opaque);
    return EncodedOutput::capture(static fn(): bool => imagepng($image));
}

test('resizing preserves transparent, partial and opaque regions', function (string $kind): void {
    $raw = geometryAlphaFixture($kind);
    $decoded = geometryPng($raw, new ImageGeometryOptions(resize: ImageResize::exact(12, 4)));
    $alpha = static fn(int $x): int => imagecolorsforindex($decoded, imagecolorat($decoded, $x, 2))['alpha'];
    expect($alpha(2))->toBe(127);
    expect(abs($alpha(6) - ($kind === 'key' ? 0 : 64)))->toBeLessThanOrEqual(1);
    expect($alpha(10))->toBe(0);
})->with(['key', 'palette', 'rgba']);

test('JPEG background is configurable for transparent pixels', function (): void {
    $raw = geometryAlphaFixture('rgba');
    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/jpeg', quality: 100, jpegBackground: new RgbColor(10, 40, 200)), ['image/png']));
    $decoded = imagecreatefromstring($result);
    $color = imagecolorsforindex($decoded, imagecolorat($decoded, 2, 4));
    expect(abs($color['red'] - 10))->toBeLessThan(25);
    expect(abs($color['green'] - 40))->toBeLessThan(25);
    expect(abs($color['blue'] - 200))->toBeLessThan(25);
});

test('WebP lossless reproduces opaque prepared pixels exactly', function (): void {
    if (!(new GdProcessor())->supports('image/png', 'image/webp') || !defined('IMG_WEBP_LOSSLESS')) {
        $this->markTestSkipped('Native lossless WebP unavailable.');
    }
    $raw = geometryFixture();
    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/webp', lossless: true), ['image/png']));
    expect(str_contains($result, 'VP8L'))->toBeTrue();
    $source = imagecreatefromstring($raw);
    $decoded = imagecreatefromstring($result);
    for ($y = 0; $y < 16; ++$y) {
        for ($x = 0; $x < 24; ++$x) {
            expect(imagecolorat($decoded, $x, $y) & 0xffffff)->toBe(imagecolorat($source, $x, $y) & 0xffffff);
        }
    }
});

test('WebP lossless preserves visible colors and transparent regions', function (): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/png', 'image/webp') || !defined('IMG_WEBP_LOSSLESS')) {
        $this->markTestSkipped('Native lossless WebP unavailable.');
    }
    $options = new ImageProcessingOptions(new GdEncodingOptions('image/webp', lossless: true), ['image/png']);
    $result = $processor->process(geometryAlphaFixture('rgba'), $options);
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);

    $pixel = static fn(int $x): array => imagecolorsforindex($decoded, imagecolorat($decoded, $x, 4));
    $partial = $pixel(12);
    expect($pixel(4)['alpha'])->toBe(127)
        ->and(abs($partial['alpha'] - 64))->toBeLessThanOrEqual(1)
        ->and([$partial['red'], $partial['green'], $partial['blue']])->toBe([20, 230, 30])
        ->and($pixel(20))->toBe(['red' => 20, 'green' => 30, 'blue' => 230, 'alpha' => 0]);
});

test('lossless WebP expands a truecolor PNG transparency key into alpha samples', function (): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/png', 'image/webp') || !defined('IMG_WEBP_LOSSLESS')) {
        $this->markTestSkipped('Native lossless WebP unavailable.');
    }
    $options = new ImageProcessingOptions(new GdEncodingOptions('image/webp', lossless: true), ['image/png']);
    $result = $processor->process(geometryAlphaFixture('key'), $options);
    $decoded = imagecreatefromstring($result);

    expect($decoded)->toBeInstanceOf(GdImage::class);
    $pixel = static fn(int $x): array => imagecolorsforindex($decoded, imagecolorat($decoded, $x, 4));
    expect($pixel(4)['alpha'])->toBe(127)
        ->and($pixel(12))->toBe(['red' => 20, 'green' => 230, 'blue' => 30, 'alpha' => 0])
        ->and($pixel(20))->toBe(['red' => 20, 'green' => 30, 'blue' => 230, 'alpha' => 0]);
});

test('re-encoding an opaque indexed PNG preserves its palette pixels', function (): void {
    $image = imagecreate(2, 1);
    $sky = imagecolorallocate($image, 10, 125, 240);
    $sand = imagecolorallocate($image, 220, 180, 95);
    imagesetpixel($image, 0, 0, $sky);
    imagesetpixel($image, 1, 0, $sand);
    $raw = EncodedOutput::capture(static fn(): bool => imagepng($image));

    $result = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png']));
    $decoded = imagecreatefromstring($result);

    expect($decoded)->toBeInstanceOf(GdImage::class)
        ->and(imageistruecolor($decoded))->toBeFalse()
        ->and(imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0)))
        ->toBe(['red' => 10, 'green' => 125, 'blue' => 240, 'alpha' => 0])
        ->and(imagecolorsforindex($decoded, imagecolorat($decoded, 1, 0)))
        ->toBe(['red' => 220, 'green' => 180, 'blue' => 95, 'alpha' => 0]);
});

test('encoding and geometry settings reject invalid combinations', function (): void {
    $invalid = [
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/png', quality: 6), ['image/png']),
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/jpeg', compressionLevel: 6), ['image/png']),
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/webp', quality: 100, lossless: true), ['image/png']),
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/jpeg', lossless: true), ['image/png']),
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/png', jpegBackground: new RgbColor(0, 0, 0)), ['image/png']),
        fn() => new ImageProcessingOptions(new GdEncodingOptions('image/webp', avifSpeed: 6), ['image/png']),
        fn() => new ImageCrop(-1, 0, 1, 1),
        fn() => new ImageCrop(0, 0, 0, 1),
        fn() => ImageResize::fit(0, 1),
        fn() => ImageResize::exact(1, -1),
        fn() => ImageResize::cover(0, 0),
        fn() => new ImageGeometryOptions(),
        fn() => new RgbColor(256, 0, 0),
    ];
    foreach ($invalid as $construct) {
        expect($construct)->toThrow(InvalidArgumentException::class);
    }
});


test('cover does not crop a source already matching the requested aspect ratio', function (): void {
    $raw = geometryFixture();
    $base = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png']));
    $covered = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::cover(24, 16))));
    expect($covered)->toBe($base);
    $thin = geometryPng($raw, new ImageGeometryOptions(resize: ImageResize::cover(1, 16)));
    expect([imagesx($thin), imagesy($thin)])->toBe([1, 16]);
});


test('geometry preserves opaque RGB PNG without a redundant alpha channel', function (): void {
    $raw = geometryFixture();
    expect(ord($raw[25]))->toBe(2);
    $options = new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(
        crop: new ImageCrop(8, 0, 8, 16),
        resize: ImageResize::exact(4, 8),
    ));
    $result = (new GdProcessor())->process($raw, $options);
    expect(ord($result[25]))->toBe(2);
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([4, 8]);
    for ($y = 0; $y < 8; ++$y) {
        for ($x = 0; $x < 4; ++$x) {
            expect(imagecolorat($decoded, $x, $y))->toBe(0x14dc1e);
        }
    }
});

test('RGB color-key PNG retains alpha after geometry', function (): void {
    $raw = geometryAlphaFixture('key');
    expect(ord($raw[25]))->toBe(2);
    $options = new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(
        resize: ImageResize::exact(12, 4),
    ));
    $result = (new GdProcessor())->process($raw, $options);
    expect(ord($result[25]))->toBe(6);
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect(imagecolorsforindex($decoded, imagecolorat($decoded, 2, 2))['alpha'])->toBe(127);
    expect(imagecolorsforindex($decoded, imagecolorat($decoded, 10, 2))['alpha'])->toBe(0);
});
