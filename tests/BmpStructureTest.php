<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\BmpStructure;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingOptions;

function bmpStructureFixture(int $depth, int $headerSize, int $height, string $pixels, int $compression = 0, int $colors = 4, ?int $fileSize = null): string
{
    $palette = $depth <= 8 ? substr("\x11\x22\x33\0\0\0\xff\0\0\xff\0\0\xff\0\0\0", 0, $colors * 4) : '';
    $offset = 14 + $headerSize + strlen($palette);
    $header = pack('V3v2V6', $headerSize, 5, $height, 1, $depth, $compression, strlen($pixels), 0, 0, $depth <= 8 ? $colors : 0, 0);
    $header .= str_repeat("\0", $headerSize - 40);
    return 'BM' . pack('VvvV', $fileSize ?? $offset + strlen($pixels), 0, 0, $offset) . $header . $palette . $pixels;
}

test('BMP reports distinct header and palette framing errors', function (string $fixture, string $message): void {
    expect(fn () => BmpStructure::assertComplete($fixture, 5, 1))->toThrow(ImageProcessingException::class, $message);
})->with([
    'short file header' => ["BM\0\0", 'Truncated BMP header.'],
    'unknown DIB header' => [bmpStructureFixture(4, 44, 1, "\0\0\0\0"), 'Unsupported BMP header.'],
    'truncated supported DIB header' => [substr(bmpStructureFixture(4, 108, 1, "\0\0\0\0"), 0, 60), 'Truncated BMP header.'],
    'palette larger than the bit depth allows' => [bmpStructureFixture(1, 40, 1, "\0\0\0\0"), 'Invalid BMP palette.'],
    'pixel offset leaves no palette' => [substr_replace(bmpStructureFixture(4, 40, 1, "\0\0\0\0"), pack('V', 54), 10, 4), 'Invalid BMP palette or pixel offset.'],
    'unsupported indexed bitfields' => [bmpStructureFixture(4, 108, 1, "\0\0\0\0", compression: 3), 'Unsupported indexed BMP compression.'],
]);

test('BMP does not compute a raster for nonpositive dimensions', function (int $width, int $height): void {
    $fixture = bmpStructureFixture(24, 40, 1, str_repeat("\0", 16));
    expect(fn () => BmpStructure::assertComplete($fixture, $width, $height))
        ->toThrow(ImageProcessingException::class, 'Invalid BMP raster dimensions.');
})->with([[0, 1], [1, 0]]);

test('BMP framing permits native decoding of truecolor bitfields', function (): void {
    $pixels = str_repeat("\0", 12);
    $masks = pack('V3', 0xf800, 0x07e0, 0x001f);
    $fixture = bmpStructureFixture(16, 40, 1, $masks . $pixels, compression: 3);
    $fixture = substr_replace($fixture, pack('V', 66), 10, 4);
    $fixture = substr_replace($fixture, pack('V', strlen($pixels)), 34, 4);

    expect(BmpStructure::assertComplete($fixture, 5, 1))->toBe([false, null]);
});

test('BMP rejects top-down RLE before native decoding', function (int $depth, int $header, int $height, int $compression, string $message): void {
    $source = bmpStructureFixture($depth, $header, $height, "\x05\x11\0\x01", $compression);
    expect(getimagesizefromstring($source)['mime'])->toBe('image/bmp');
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions('image/png', ['image/bmp'])))
        ->toThrow(ImageProcessingException::class, $message);
})->with([
    [4, 40, -2, 2, 'Invalid BMP RLE header'],
    [8, 40, -2, 1, 'Invalid BMP RLE header'],
]);

test('uncompressed short palettes reject invalid indices and ignore row padding', function (int $depth, int $colors, string $valid, string $invalid): void {
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    // A 5-pixel row, padded to a four-byte boundary. Test both row orders.
    foreach ([2, -2] as $height) {
        $source = bmpStructureFixture($depth, 40, $height, $valid . $valid, colors: $colors);
        expect(imagecreatefromstring($processor->process($source, $options)))->toBeInstanceOf(GdImage::class);
        $source = bmpStructureFixture($depth, 40, $height, $valid . $invalid, colors: $colors);
        expect(fn() => $processor->process($source, $options))
            ->toThrow(ImageProcessingException::class, 'unavailable palette entry');
    }
})->with([
    [1, 1, "\x07\xff\xff\xff", "\x87\xff\xff\xff"],
    [4, 4, "\x12\x32\x1f\xff", "\x12\x32\x4f\xff"],
    [8, 4, "\x01\x02\x03\x02\x01\xff\xff\xff", "\x01\x02\x03\x02\x04\xff\xff\xff"],
]);

test('BMP checks declared file and pixel bounds independently of native decoder recovery', function (): void {
    $row = str_repeat("\x11\x22\x33", 5) . "\0";
    $raw = bmpStructureFixture(24, 40, 2, $row . $row);
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    expect(imagecreatefromstring($processor->process($raw, $options)))->toBeInstanceOf(GdImage::class);
    expect($processor->process($raw . 'trailing', $options))->toBe($processor->process($raw, $options));
    foreach ([
        [substr_replace($raw, pack('V', 54 + 16), 2, 4), 'Truncated BMP pixel data'],
        [substr_replace($raw, pack('V', 53), 10, 4), 'Invalid BMP pixel offset'],
        [substr_replace($raw, pack('v', 2), 26, 2), 'Invalid BMP planes or bit depth'],
        [substr($raw, 0, -1), 'Invalid BMP file size'],
    ] as [$invalid, $message]) {
        expect(fn() => $processor->process($invalid, $options))->toThrow(ImageProcessingException::class, $message);
    }
});

test('truecolor Windows V4/V5 BMP is unaffected by indexed palette restriction', function (int $header): void {
    $row = str_repeat("\x11\x22\x33", 5) . "\0";
    $raw = bmpStructureFixture(24, $header, 2, $row . $row);
    $output = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/bmp']));
    $decoded = imagecreatefromstring($output);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect(imagecolorat($decoded, 4, 1))->toBe(0x332211);
})->with([108, 124]);


test('legacy OS/2 core and extended BMP headers retain their native palette layout', function (int $header): void {
    $palette = "\x11\x22\x33" . "\0\0\xff" . "\0\xff\0" . "\xff\0\0";
    $row = "\x12\x32\x10\0";
    if ($header === 12) {
        // CORE has a complete 16-entry, three-byte palette and no size field.
        $palette .= str_repeat("\0", 36);
        $offset = 26 + strlen($palette);
        $raw = 'BM' . pack('VvvV', $offset + 8, 0, 0, $offset)
            . pack('Vv4', 12, 5, 2, 1, 4) . $palette . $row . $row;
    } else {
        $raw = bmpStructureFixture(4, 64, 2, $row . $row);
    }
    $output = (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/bmp']));
    $decoded = imagecreatefromstring($output);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([5, 2]);
    foreach ([1, 2, 3, 2, 1] as $x => $index) {
        $color = imagecolorsforindex($decoded, imagecolorat($decoded, $x, 1));
        expect([$color['red'], $color['green'], $color['blue']])->toBe(
            [[51, 34, 17], [255, 0, 0], [0, 255, 0], [0, 0, 255]][$index],
        );
    }
})->with([12, 64]);


test('GD-style uncompressed BMP size fields omit padding but the complete physical raster is required', function (int $depth): void {
    $row = $depth === 8 ? "\x01\x02\x03\x02\x01\0\0\0" : str_repeat("\x11\x22\x33", 5) . "\0";
    $raw = bmpStructureFixture($depth, 40, 2, $row . $row);
    $offset = $depth === 8 ? 70 : 54;
    $packedSize = 5 * intdiv($depth, 8) * 2;
    $legacy = substr_replace($raw, pack('V', $offset + $packedSize), 2, 4);
    $legacy = substr_replace($legacy, pack('V', $packedSize), 34, 4);
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    expect($processor->process($legacy, $options))->toBe($processor->process($raw, $options));
    expect($processor->process($legacy . 'trailing', $options))->toBe($processor->process($raw, $options));
    foreach ([
        substr($legacy, 0, -1),
        substr_replace($legacy, pack('V', $packedSize - 1), 34, 4),
        substr_replace($legacy, pack('V', $offset + $packedSize - 1), 2, 4),
    ] as $invalid) {
        expect(fn() => $processor->process($invalid, $options))
            ->toThrow(ImageProcessingException::class, 'Truncated BMP pixel data');
    }
})->with([8, 24]);


test('indexed Windows V4/V5 BMP retains its actual palette rather than header color masks', function (int $header, int $depth, bool $rle): void {
    $row = $depth === 4 ? "\x12\x32\x10\0" : "\x01\x02\x03\x02\x01\0\0\0";
    $literal = $depth === 4 ? "\x12\x32\x10\0" : "\x01\x02\x03\x02\x01\0";
    $pixels = $rle ? str_repeat("\0\x05" . $literal . "\0\0", 2) . "\0\x01" : $row . $row;
    $compression = $rle ? ($depth === 4 ? 2 : 1) : 0;
    $raw = bmpStructureFixture($depth, $header, 2, $pixels, $compression);
    // Nonzero extra DIB metadata must not be interpreted as a palette.
    $raw = substr_replace($raw, str_repeat("\x99\x88\x77\0", 4), 54, 16);
    $expected = bmpStructureFixture($depth, 40, 2, $pixels, $compression);
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    $output = $processor->process($raw, $options);
    expect($output)->toBe($processor->process($expected, $options));
    $decoded = imagecreatefromstring($output);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    foreach ([1, 2, 3, 2, 1] as $x => $index) {
        $color = imagecolorsforindex($decoded, imagecolorat($decoded, $x, 1));
        expect([$color['red'], $color['green'], $color['blue']])->toBe(
            [[51, 34, 17], [255, 0, 0], [0, 255, 0], [0, 0, 255]][$index],
        );
    }

    // An invalid offset into the extended header must not become valid
    // after removing that metadata for the native reader.
    $invalid = substr_replace($raw, pack('V', 54), 10, 4);
    expect(fn() => $processor->process($invalid, $options))
        ->toThrow(ImageProcessingException::class, 'Invalid BMP pixel offset');
})->with([108, 124])->with([4, 8])->with([false, true]);

test('indexed extended BMP preserves a nonzero palette gap and unspecified file size', function (): void {
    $row = "\x01\x02\x03\x02\x01\0\0\0";
    $raw = bmpStructureFixture(8, 124, 2, $row . $row, fileSize: 0);
    $offset = 14 + 124 + 16;
    $raw = substr_replace($raw, 'metadata-gap', $offset, 0);
    $raw = substr_replace($raw, pack('V', $offset + strlen('metadata-gap')), 10, 4);
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    expect($processor->process($raw, $options))->toBe(
        $processor->process(bmpStructureFixture(8, 40, 2, $row . $row), $options),
    );
});


test('extended BMP header adaptation preserves one-bit rows and both uncompressed row orders', function (int $header, int $depth, int $height): void {
    $row = match ($depth) {
        1 => "\xa8\0\0\0",
        4 => "\x12\x32\x10\0",
        8 => "\x01\x02\x03\x02\x01\0\0\0",
    };
    $otherRow = match ($depth) {
        1 => "\x50\0\0\0",
        4 => "\x23\x13\x20\0",
        8 => "\x02\x03\x01\x03\x02\0\0\0",
    };
    $colors = $depth === 1 ? 2 : 4;
    $raw = bmpStructureFixture($depth, $header, $height, $row . $otherRow, colors: $colors);
    $raw = substr_replace($raw, str_repeat("\x89\xab\xcd\0", 4), 54, 16);
    $expected = bmpStructureFixture($depth, 40, $height, $row . $otherRow, colors: $colors);
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    expect(\Componenta\Image\Gd\Internal\BmpStructure::prepareForDecode($raw))->toBe($expected);
    expect($processor->process($raw, $options))->toBe($processor->process($expected, $options));
    $decoded = imagecreatefromstring($processor->process($raw, $options));
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([5, 2]);
    // Distinct first pixels make accidental vertical inversion observable.
    $upper = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 0));
    $lower = imagecolorsforindex($decoded, imagecolorat($decoded, 0, 1));
    $first = [255, 0, 0];
    $second = $depth === 1 ? [51, 34, 17] : [0, 255, 0];
    expect([$upper['red'], $upper['green'], $upper['blue']])->toBe($height < 0 ? $first : $second);
    expect([$lower['red'], $lower['green'], $lower['blue']])->toBe($height < 0 ? $second : $first);
})->with([108, 124])->with([1, 4, 8])->with([2, -2]);

test('header adaptation preserves caller bytes and the entire validated suffix', function (): void {
    $row = "\x01\x02\x03\x02\x01\0\0\0";
    $raw = bmpStructureFixture(8, 124, 2, $row . $row) . 'trailing bytes';
    $snapshot = $raw;
    $adapted = \Componenta\Image\Gd\Internal\BmpStructure::prepareForDecode($raw);
    expect($raw)->toBe($snapshot);
    expect(strlen($adapted))->toBe(strlen($raw) - 84);
    expect(substr($adapted, 54))->toBe(substr($raw, 138));
    expect($adapted)->toBe(bmpStructureFixture(8, 40, 2, $row . $row) . 'trailing bytes');
});
