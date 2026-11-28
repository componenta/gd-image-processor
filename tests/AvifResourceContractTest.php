<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessingLimits;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\Internal\AvifStructure;
use Componenta\Image\Gd\Internal\EncodedOutput;

function processingAvifBox(string $type, string $payload): string
{
    return pack('N', strlen($payload) + 8) . $type . $payload;
}

function processingAvifMetadata(string $properties): string
{
    return processingAvifBox('meta', pack('N', 0)
        . processingAvifBox('iprp', processingAvifBox('ipco', $properties)));
}

function processingAvifFileType(): string
{
    return processingAvifBox('ftyp', 'avif' . pack('N', 0) . 'avif');
}

test('AVIF rejects duplicate metadata before reading its properties', function (): void {
    if (!(new GdProcessor())->supports('image/avif', 'image/png')) {
        $this->markTestSkipped('AVIF codec unavailable.');
    }
    $image = imagecreatetruecolor(16, 8);
    $valid = EncodedOutput::capture(static fn(): bool => imageavif($image, null, 80));
    $property = processingAvifBox('ispe', pack('N3', 0, 16, 8));
    $source = $valid . processingAvifMetadata(str_repeat($property, 100000));
    expect(getimagesizefromstring($source)['mime'])->toBe('image/avif');
    expect(strlen($source))->toBeLessThan(33554432);
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/avif'])))->toThrow(ImageProcessingException::class, 'Duplicate AVIF metadata box');
});

test('duplicate AVIF file type and property containers are rejected', function (string $kind): void {
    $ftyp = processingAvifFileType();
    $propertyContainer = processingAvifBox('iprp', processingAvifBox('ipco', ''));
    $raw = $kind === 'ftyp'
        ? $ftyp . $ftyp
        : $ftyp . processingAvifBox('meta', pack('N', 0) . $propertyContainer . $propertyContainer);
    $expected = $kind === 'ftyp' ? 'Duplicate AVIF file type box' : 'Duplicate AVIF item properties box';
    expect(fn() => AvifStructure::assertSupported($raw))->toThrow(ImageProcessingException::class, $expected);
})->with(['ftyp', 'iprp']);

test('AVIF metadata is bounded by the maximum addressable property index', function (): void {
    // An ipma association has at most 15 bits for its property index.
    $ftyp = processingAvifFileType();
    $property = processingAvifBox('ispe', pack('N3', 0, 16, 8));
    $boundary = str_repeat($property, 0x7fff);
    // The structural guard deliberately accepts a partial synthetic container;
    // this isolates the metadata budget from the native decoder.
    AvifStructure::assertSupported($ftyp . processingAvifMetadata($boundary));
    expect(fn() => AvifStructure::assertSupported($ftyp . processingAvifMetadata($boundary . $property)))
        ->toThrow(ImageProcessingException::class, 'AVIF property count exceeds supported limit');
});
