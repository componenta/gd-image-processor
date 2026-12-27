<?php

declare(strict_types=1);

use Componenta\Image\Gd\Internal\JpegStructure;
use Componenta\Image\Gd\Internal\JpegOrientation;
use Componenta\Image\Gd\Internal\NativeOperation;
use Componenta\Image\Processing\Exception\ImageProcessingException;

function jpegMarkerFixture(string $markers, string $scan = "\xff\x00\x11\xff\xd0\x22", string $tail = "\xff\xd9"): string
{
    return "\xff\xd8" . $markers . "\xff\xda\0\x02" . $scan . $tail;
}

function jpegMarkerSegment(int $marker, string $payload): string
{
    return "\xff" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
}

test('one JPEG marker walk extracts only actual header EXIF and accepts stuffed bytes and restart markers', function (bool $little): void {
    $tiff = $little
        ? 'II' . pack('vVvvvVv', 42, 8, 1, 0x112, 3, 1, 6) . "\0\0" . pack('V', 0)
        : 'MM' . pack('nNnnnNn', 42, 8, 1, 0x112, 3, 1, 6) . "\0\0" . pack('N', 0);
    $segment = jpegMarkerSegment(0xe1, "Exif\0\0" . $tiff);
    // Comment and non-EXIF APP1 payloads may contain marker-like bytes.
    $header = jpegMarkerSegment(0xfe, $segment) . jpegMarkerSegment(0xe1, 'XMP' . $segment)
        . "\xff" . $segment;
    $raw = jpegMarkerFixture($header);
    expect(JpegStructure::inspect($raw))->toBe($tiff);
    expect(NativeOperation::run(static fn(): int => JpegOrientation::readTiff($tiff)))->toBe(6);
    expect(JpegStructure::inspect(jpegMarkerFixture(jpegMarkerSegment(0xfe, $segment))))->toBeNull();
    // Container framing errors have precedence over duplicate EXIF.
    expect(fn() => JpegStructure::inspect(jpegMarkerFixture($segment . $segment, tail: '')))
        ->toThrow(ImageProcessingException::class, 'missing its end marker');
    expect(fn() => JpegStructure::inspect(jpegMarkerFixture($segment . $segment)))
        ->toThrow(ImageProcessingException::class, 'Duplicate JPEG EXIF');
})->with([true, false]);

test('EXIF after the first scan or after EOI cannot change primary orientation', function (): void {
    $tiff = 'II' . pack('vVvvvVv', 42, 8, 1, 0x112, 3, 1, 6) . "\0\0" . pack('V', 0);
    $segment = jpegMarkerSegment(0xe1, "Exif\0\0" . $tiff);
    $late = jpegMarkerFixture('', tail: $segment . "\xff\xda\0\x02\x11\xff\xd9");
    expect(JpegStructure::inspect($late))->toBeNull();
    expect(JpegStructure::inspect(jpegMarkerFixture('') . $segment))->toBeNull();
    expect(JpegStructure::inspect(jpegMarkerFixture($segment, tail: $segment . "\xff\xda\0\x02\x11\xff\xd9")))->toBe($tiff);
});

test('empty actual EXIF is not confused with an absent APP1', function (): void {
    $segment = jpegMarkerSegment(0xe1, "Exif\0\0");
    expect(JpegStructure::inspect(jpegMarkerFixture($segment)))->toBe('');
    expect(fn() => NativeOperation::run(static fn(): int => JpegOrientation::readTiff('')))
        ->toThrow(ImageProcessingException::class, 'Invalid JPEG EXIF TIFF header');
    expect(fn() => JpegStructure::inspect(jpegMarkerFixture($segment . $segment)))
        ->toThrow(ImageProcessingException::class, 'Duplicate JPEG EXIF');
});

test('rejects invalid JPEG framing before decoding pixels', function (string $fixture, string $reason): void {
    expect(fn () => JpegStructure::inspect($fixture))->toThrow(ImageProcessingException::class, $reason);
})->with([
    'absent start marker' => ["\xff\xd9", 'Missing JPEG start marker.'],
    'no marker after start' => ["\xff\xd8data", 'Invalid JPEG marker boundary.'],
    'end before scan' => ["\xff\xd8\xff\xd9", 'JPEG end marker precedes image data.'],
    'incomplete marker length' => ["\xff\xd8\xff\xe0\0", 'Invalid or incomplete JPEG marker.'],
    'truncated marker code' => [jpegMarkerFixture('', scan: 'scan', tail: "\xff"), 'missing its end marker'],
    'scan with no end marker' => [jpegMarkerFixture('', scan: 'scan', tail: ''), 'missing its end marker'],
]);

test('accepts a standalone TEM marker before the first scan', function (): void {
    expect(JpegStructure::inspect(jpegMarkerFixture("\xff\x01")))->toBeNull();
});

test('rejects invalid primary TIFF directory metadata with a specific diagnostic', function (string $tiff, string $reason): void {
    expect(fn () => JpegOrientation::readTiff($tiff))->toThrow(ImageProcessingException::class, $reason);
})->with([
    'wrong TIFF signature' => ['II' . pack('vV', 41, 8), 'Invalid JPEG EXIF TIFF header.'],
    'offset before directory' => ['II' . pack('vV', 42, 4) . str_repeat("\0", 8), 'Invalid JPEG EXIF IFD0 offset.'],
    'directory entry absent' => ['II' . pack('vVvV', 42, 8, 1, 0), 'Truncated JPEG EXIF IFD0 directory.'],
]);
