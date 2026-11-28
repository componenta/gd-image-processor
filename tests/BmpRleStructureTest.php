<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingOptions;

function bmpRleFixture(int $depth, string $packets, ?int $declaredDataSize = null, ?int $declaredFileSize = null, int $paletteCount = 4): string
{
    $palette = "\x11\x22\x33\0" . "\0\0\xff\0" . "\0\xff\0\0" . "\xff\0\0\0";
    $palette .= str_repeat("\0", ($paletteCount - 4) * 4);
    $offset = 54 + strlen($palette);
    return 'BM' . pack('VvvV', $declaredFileSize ?? $offset + strlen($packets), 0, 0, $offset)
        . pack('V3v2V6', 40, 5, 2, 1, $depth, $depth === 8 ? 1 : 2,
            $declaredDataSize ?? strlen($packets), 0, 0, $paletteCount, 0)
        . $palette . $packets;
}

test('BMP RLE rejects clipped runs and incomplete command streams', function (int $depth, string $kind, string $message): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/bmp', 'image/png')) {
        $this->markTestSkipped('Native BMP decoding unavailable.');
    }
    $run = $depth === 8 ? "\x05\x01" : "\x05\x11";
    $packets = match ($kind) {
        'missing end marker' => $run . "\0\0" . $run . "\0\0",
        'clipped run' => "\x06\x11\0\x01",
        'clipped literal' => "\0\x06" . str_repeat("\x11", $depth === 8 ? 6 : 4) . "\0\x01",
        'outside delta' => "\0\x02\x06\0\0\x01",
        'truncated delta' => "\0\x02\x01",
        'extra row' => $run . "\0\0" . $run . "\0\0" . $run . "\0\x01",
        'truncated literal' => "\0\x05\x11",
        'outside declared data' => $run . "\0\x01",
        'invalid encoded palette index' => ($depth === 8 ? "\x05\x04" : "\x05\x14") . "\0\x01",
        'invalid literal palette index' => "\0\x03" . ($depth === 8 ? "\x01\x02\x04\0" : "\x12\x40") . "\0\x01",
    };
    $source = bmpRleFixture($depth, $packets, $kind === 'outside declared data' ? 2 : null);
    expect(getimagesizefromstring($source)['mime'])->toBe('image/bmp');
    expect(fn() => $processor->process($source, new ImageProcessingOptions('image/png', ['image/bmp'])))
        ->toThrow(ImageProcessingException::class, $message);
})->with([4, 8])->with([
    ['missing end marker', 'missing its end marker'],
    ['clipped run', 'run exceeds image width'],
    ['clipped literal', 'run exceeds image width'],
    ['outside delta', 'delta exceeds image dimensions'],
    ['truncated delta', 'Truncated BMP RLE delta'],
    ['extra row', 'extends beyond the image'],
    ['truncated literal', 'Truncated BMP RLE literal run'],
    ['outside declared data', 'missing its end marker'],
    ['invalid encoded palette index', 'unavailable palette entry'],
    ['invalid literal palette index', 'unavailable palette entry'],
]);

test('BMP RLE accepts valid literal packets, row endings and sparse deltas', function (int $depth): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/bmp', 'image/png')) {
        $this->markTestSkipped('Native BMP decoding unavailable.');
    }
    // Bottom row: red, green, blue, green, red. Top row: two skipped
    // palette-zero pixels, then three red pixels.
    $literal = $depth === 8 ? "\x01\x02\x03\x02\x01\0" : "\x12\x32\x10\0";
    $run = $depth === 8 ? "\x03\x01" : "\x03\x11";
    $source = bmpRleFixture($depth, "\0\x05" . $literal . "\0\0\0\x02\x02\0" . $run . "\0\0\0\x01");
    $output = $processor->process($source, new ImageProcessingOptions('image/png', ['image/bmp']));
    $image = imagecreatefromstring($output);
    expect($image)->toBeInstanceOf(GdImage::class);
    expect([imagesx($image), imagesy($image)])->toBe([5, 2]);
    foreach ([[0, 0, 1, 1, 1], [1, 2, 3, 2, 1]] as $y => $row) {
        foreach ($row as $x => $index) {
            $color = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            expect([$color['red'], $color['green'], $color['blue']])->toBe(
                [[51, 34, 17], [255, 0, 0], [0, 255, 0], [0, 0, 255]][$index],
            );
        }
    }
})->with([4, 8]);

test('BMP RLE honors declared bounds and permits trailing bytes after EOB', function (int $depth): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/bmp', 'image/png')) {
        $this->markTestSkipped('Native BMP decoding unavailable.');
    }
    $run = $depth === 8 ? "\x05\x01" : "\x05\x11";
    $raw = bmpRleFixture($depth, $run . "\0\x01");
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    expect($processor->process($raw . 'trailing data', $options))->toBe($processor->process($raw, $options));
    expect(fn() => $processor->process(bmpRleFixture($depth, $run . "\0\x01", 100), $options))
        ->toThrow(ImageProcessingException::class, 'Truncated BMP RLE data');
    expect(fn() => $processor->process(bmpRleFixture($depth, $run . "\0\x01", null, 1000), $options))
        ->toThrow(ImageProcessingException::class, 'Invalid BMP RLE file size');
})->with([4, 8]);


test('complete RLE BMP retains indexed PNG and ignores unused RLE4 nibble', function (int $depth): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/bmp', 'image/png')) {
        $this->markTestSkipped('Native BMP decoding unavailable.');
    }
    $row = $depth === 8 ? "\x05\x01" : "\x04\x11\x01\x1f";
    $raw = bmpRleFixture($depth, $row . "\0\0" . $row . "\0\x01");
    $output = $processor->process($raw, new ImageProcessingOptions('image/png', ['image/bmp']));
    expect(ord($output[25]))->toBe(3);
    $image = imagecreatefromstring($output);
    expect($image)->toBeInstanceOf(GdImage::class);
    expect([imagesx($image), imagesy($image)])->toBe([5, 2]);
    expect(imagecolorsforindex($image, imagecolorat($image, 4, 1))['red'])->toBe(255);
})->with([4, 8]);


test('literal palette validation handles both binary masks and ignores unused padding', function (int $depth, int $paletteCount): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/bmp', 'image/png')) {
        $this->markTestSkipped('Native BMP decoding unavailable.');
    }
    $last = $paletteCount - 1;
    $valid = $depth === 8
        ? "\x00\x01\x02\x01" . chr($last) . "\xff"
        : "\x01\x21" . chr(($last << 4) | 15) . "\xff";
    $invalid = $depth === 8
        ? "\x00\x01\x02\x01" . chr($paletteCount) . "\xff"
        : "\x01\x21" . chr(($paletteCount << 4) | 15) . "\xff";
    $run = $depth === 8 ? "\x05\x01" : "\x05\x11";
    $options = new ImageProcessingOptions('image/png', ['image/bmp']);
    $source = bmpRleFixture($depth, "\0\x05" . $valid . "\0\0" . $run . "\0\x01", paletteCount: $paletteCount);
    expect(imagecreatefromstring($processor->process($source, $options)))->toBeInstanceOf(GdImage::class);
    $source = bmpRleFixture($depth, "\0\x05" . $invalid . "\0\0" . $run . "\0\x01", paletteCount: $paletteCount);
    expect(fn() => $processor->process($source, $options))
        ->toThrow(ImageProcessingException::class, 'unavailable palette entry');

    // Also exercise an invalid entry inside the complete-byte span, not just
    // the high nibble of the final odd RLE4 literal byte.
    $invalid = $depth === 8 ? chr($paletteCount) . substr($valid, 1)
        : chr($paletteCount << 4) . substr($valid, 1);
    $source = bmpRleFixture($depth, "\0\x05" . $invalid . "\0\0" . $run . "\0\x01", paletteCount: $paletteCount);
    expect(fn() => $processor->process($source, $options))
        ->toThrow(ImageProcessingException::class, 'unavailable palette entry');
})->with([[4, 4], [4, 15], [8, 4], [8, 255]]);
