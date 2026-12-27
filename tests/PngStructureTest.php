<?php

declare(strict_types=1);

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Gd\Internal\PngStructure;

function pngStructureFixture(): string
{
    $image = imagecreatetruecolor(12, 8);
    return EncodedOutput::capture(static fn(): bool => imagepng($image));
}

function processingPngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
}

test('PNG framing requires a complete IHDR immediately after the signature', function (): void {
    $fixture = pngStructureFixture();
    expect(fn () => PngStructure::assertSupported(substr($fixture, 0, 32), false))
        ->toThrow(ImageProcessingException::class, 'Invalid PNG image header.');
    expect(fn () => PngStructure::assertSupported(substr_replace($fixture, 'TEXT', 12, 4), false))
        ->toThrow(ImageProcessingException::class, 'Invalid PNG image header.');
});

test('an opaque 16-bit PNG requires explicit permission to reduce bit depth', function (): void {
    $fixture = "\x89PNG\r\n\x1a\n" . processingPngChunk('IHDR', pack('NNCCCCC', 1, 1, 16, 2, 0, 0, 0))
        . processingPngChunk('IDAT', gzcompress("\0" . pack('n3', 0x7654, 0x1234, 0xfefe)))
        . processingPngChunk('IEND', '');

    expect(PngStructure::assertSupported($fixture, false))->toBeTrue();
    expect(fn () => PngStructure::assertSupported($fixture, true))
        ->toThrow(ImageProcessingException::class, 'GD cannot preserve the bit depth of this PNG.');
});

function processingPngFrameControl(): string
{
    return pack('N5n2C2', 0, 12, 8, 0, 0, 1, 10, 0, 0);
}

test('PNG rejects animation chunks even outside the normal APNG order', function (string $type, string $placement): void {
    $source = pngStructureFixture();
    $payload = match ($type) {
        'acTL' => pack('N2', 2, 0),
        'fcTL' => processingPngFrameControl(),
        'fdAT' => pack('N', 1) . gzcompress(str_repeat("\0", 8 * (12 * 4 + 1))),
    };
    $offset = $placement === 'before' ? 33 : strlen($source) - 12;
    $mutated = substr_replace($source, processingPngChunk($type, $payload), $offset, 0);

    expect(fn() => (new GdProcessor())->process($mutated, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/png'])))
        ->toThrow(ImageProcessingException::class, 'Animated PNG');
})->with([
    ['acTL', 'before'],
    ['acTL', 'after'],
    ['fcTL', 'before'],
    ['fcTL', 'after'],
    ['fdAT', 'after'],
]);

test('PNG rejects damaged chunk framing after image data and permits complete ancillary chunks', function (): void {
    $source = pngStructureFixture();
    $prefix = substr($source, 0, -12);
    $options = new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/png']);
    $iend = processingPngChunk('IEND', '');
    $complete = $prefix . processingPngChunk('tEXt', "note\0ok") . $iend;
    expect(getimagesizefromstring((new GdProcessor())->process($complete, $options))['mime'])->toBe('image/png');
    foreach ([
        $prefix,
        $prefix . pack('N', 100) . 'tEXt' . 'short',
        $prefix . processingPngChunk('IEND', 'unexpected'),
        $prefix . processingPngChunk('IHDR', substr($source, 16, 13)) . $iend,
    ] as $malformed) {
        expect(fn() => (new GdProcessor())->process($malformed, $options))->toThrow(ImageProcessingException::class);
    }
});

test('PNG preserves support for valid data with bytes after the completed image', function (): void {
    $raw = pngStructureFixture() . 'trailing data';
    $output = (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/png']));
    expect(getimagesizefromstring($output)['mime'])->toBe('image/png');
});


test('PNG rejects ambiguous palette and transparency metadata before native decoding', function (string $kind, string $message): void {
    // Independent RGB PNG with two distinct pixels and valid CRCs.
    $head = "\x89PNG\r\n\x1a\n" . processingPngChunk('IHDR', pack('N2C5', 2, 1, 8, 2, 0, 0, 0));
    $palette = processingPngChunk('PLTE', "\xff\0\0\0\xff\0");
    $transparent = processingPngChunk('tRNS', pack('n3', 255, 0, 0));
    $otherKey = processingPngChunk('tRNS', pack('n3', 0, 255, 0));
    $compressed = gzcompress("\0\xff\0\0\0\xff\0");
    $data = processingPngChunk('IDAT', $compressed);
    $note = processingPngChunk('tEXt', "note\0valid");
    $iend = processingPngChunk('IEND', '');
    $chunks = match ($kind) {
        'duplicate palette' => $palette . $palette . $data,
        'duplicate transparency' => $transparent . $otherKey . $data,
        'late palette' => $data . $palette,
        'late transparency' => $data . $transparent,
        'palette after transparency' => $transparent . $palette . $data,
        'interrupted IDAT' => processingPngChunk('IDAT', substr($compressed, 0, 4)) . $note
            . processingPngChunk('IDAT', substr($compressed, 4)),
    };
    $source = $head . $chunks . $iend;
    expect(fn() => \Componenta\Image\Gd\Internal\PngStructure::assertSupported($source, true))
        ->toThrow(ImageProcessingException::class, $message);
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions('image/png', ['image/png'])))
        ->toThrow(ImageProcessingException::class, $message);
})->with([
    ['duplicate palette', 'Invalid or duplicate PNG palette chunk'],
    ['duplicate transparency', 'Invalid or duplicate PNG transparency chunk'],
    ['late palette', 'Invalid or duplicate PNG palette chunk'],
    ['late transparency', 'Invalid or duplicate PNG transparency chunk'],
    ['palette after transparency', 'Invalid or duplicate PNG palette chunk'],
    ['interrupted IDAT', 'Invalid PNG image data order'],
]);

test('PNG accepts adjacent split image data and optional RGB palette followed by transparency', function (): void {
    $source = "\x89PNG\r\n\x1a\n" . processingPngChunk('IHDR', pack('N2C5', 2, 1, 8, 2, 0, 0, 0))
        . processingPngChunk('PLTE', "\xff\0\0\0\xff\0")
        . processingPngChunk('tRNS', pack('n3', 255, 0, 0));
    $data = gzcompress("\0\xff\0\0\0\xff\0");
    $source .= processingPngChunk('IDAT', substr($data, 0, 4))
        . processingPngChunk('IDAT', substr($data, 4))
        . processingPngChunk('tEXt', "note\0valid")
        . processingPngChunk('IEND', '');
    $result = (new GdProcessor())->process($source, new ImageProcessingOptions('image/png', ['image/png']));
    $image = imagecreatefromstring($result);
    expect($image)->toBeInstanceOf(GdImage::class);
    expect(imagecolorat($image, 0, 0))->toBe(imagecolortransparent($image));
    expect(imagecolorat($image, 1, 0))->toBe(0x00ff00);
});
