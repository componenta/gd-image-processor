<?php

declare(strict_types=1);

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Gd\Internal\EncodedOutput;

function pngStructureFixture(): string
{
    $image = imagecreatetruecolor(12, 8);
    return EncodedOutput::capture(static fn(): bool => imagepng($image));
}

function processingPngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . hash('crc32b', $type . $data, true);
}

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
