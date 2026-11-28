<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessingLimits;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\Internal\EncodedOutput;

function processingOrientationFixture(int $orientation, bool $littleEndian): string
{
    $image = imagecreatetruecolor(40, 24);
    $colors = [[240, 10, 10], [10, 240, 10], [10, 10, 240], [240, 240, 10]];
    foreach ($colors as $index => [$r, $g, $b]) {
        $x = ($index % 2) * 20;
        $y = intdiv($index, 2) * 12;
        imagefilledrectangle($image, $x, $y, $x + 19, $y + 11, imagecolorallocate($image, $r, $g, $b));
    }
    $jpeg = EncodedOutput::capture(static fn(): bool => imagejpeg($image, null, 100));
    $exif = $littleEndian
        ? "Exif\0\0II" . pack('vVvvvVv', 42, 8, 1, 0x112, 3, 1, $orientation) . "\0\0" . pack('V', 0)
        : "Exif\0\0MM" . pack('nNnnnNn', 42, 8, 1, 0x112, 3, 1, $orientation) . "\0\0" . pack('N', 0);
    return substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
}

test('all EXIF orientations preserve visual corner positions', function (int $orientation, array $corners, bool $littleEndian, string $xmpPlacement): void {
    $source = processingOrientationFixture($orientation, $littleEndian);
    if ($xmpPlacement !== 'none') {
        // XMP and EXIF are both valid APP1 segments. The XMP packet is not
        // TIFF data and must not be passed to the native EXIF reader.
        $payload = "http://ns.adobe.com/xap/1.0/\0"
            . '<x:xmpmeta xmlns:x="adobe:ns:meta/"/>';
        $xmp = "\xff\xe1" . pack('n', strlen($payload) + 2) . $payload;
        $offset = $xmpPlacement === 'before'
            ? 2
            : 4 + unpack('n', $source, 4)[1];
        $source = substr_replace($source, $xmp, $offset, 0);
    }
    $result = (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg']));
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    $width = $orientation >= 5 ? 24 : 40;
    $height = $orientation >= 5 ? 40 : 24;
    expect(imagesx($decoded))->toBe($width);
    expect(imagesy($decoded))->toBe($height);
    $palette = [[240, 10, 10], [10, 240, 10], [10, 10, 240], [240, 240, 10]];
    foreach ($corners as $index => $color) {
        $x = intdiv($width * (($index % 2) * 2 + 1), 4);
        $y = intdiv($height * (intdiv($index, 2) * 2 + 1), 4);
        $pixel = imagecolorat($decoded, $x, $y);
        $actual = [($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255];
        foreach ($palette[$color] as $channel => $expected) {
            expect(abs($actual[$channel] - $expected))->toBeLessThan(40);
        }
    }
})->with([
    '1 little' => [1, [0, 1, 2, 3], true],
    '2 little' => [2, [1, 0, 3, 2], true],
    '3 little' => [3, [3, 2, 1, 0], true],
    '4 little' => [4, [2, 3, 0, 1], true],
    '5 little' => [5, [0, 2, 1, 3], true],
    '6 little' => [6, [2, 0, 3, 1], true],
    '7 little' => [7, [3, 1, 2, 0], true],
    '8 little' => [8, [1, 3, 0, 2], true],
    '1 big' => [1, [0, 1, 2, 3], false],
    '2 big' => [2, [1, 0, 3, 2], false],
    '3 big' => [3, [3, 2, 1, 0], false],
    '4 big' => [4, [2, 3, 0, 1], false],
    '5 big' => [5, [0, 2, 1, 3], false],
    '6 big' => [6, [2, 0, 3, 1], false],
    '7 big' => [7, [3, 1, 2, 0], false],
    '8 big' => [8, [1, 3, 0, 2], false],
])->with(['without XMP' => 'none', 'XMP before EXIF' => 'before', 'XMP after EXIF' => 'after']);

test('rotation is subject to both dimension limits', function (): void {
    expect(fn() => (new GdProcessor())->process(processingOrientationFixture(6, true), new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg']), new ImageProcessingLimits(maxHeight: 30)))
        ->toThrow(ImageProcessingException::class, 'Oriented image dimensions');
});

test('malformed EXIF and invalid orientation remain rejected', function (string $kind): void {
    $source = processingOrientationFixture(9, true);
    if ($kind === 'invalid TIFF alignment') {
        $source = substr_replace($source, 'ZZ', 12, 2);
    }
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg'])))->toThrow(ImageProcessingException::class);
})->with(['invalid orientation', 'invalid TIFF alignment']);


test('JPEG rejects ambiguous duplicate EXIF metadata rather than choosing an arbitrary orientation', function (bool $littleEndian, bool $sameOrientation): void {
    $source = processingOrientationFixture(1, $littleEndian);
    $second = processingOrientationFixture($sameOrientation ? 1 : 6, !$littleEndian);
    $length = unpack('nlength', $second, 4)['length'];
    $segment = substr($second, 2, $length + 2);
    $source = substr_replace($source, $segment, 4 + unpack('nlength', $source, 4)['length'], 0);
    expect(getimagesizefromstring($source)['mime'])->toBe('image/jpeg');
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg'])))
        ->toThrow(ImageProcessingException::class, 'Duplicate JPEG EXIF');
})->with([true, false])->with([true, false]);


/** @param list<array{int,int,int}> $entries type, count, inline value */
function processingOrientationTagFixture(bool $littleEndian, array $entries): string
{
    $raw = processingOrientationFixture(1, $littleEndian);
    $short = $littleEndian ? 'v' : 'n';
    $long = $littleEndian ? 'V' : 'N';
    $tiff = ($littleEndian ? 'II' : 'MM') . pack($short . $long . $short, 42, 8, count($entries));
    foreach ($entries as [$type, $count, $value]) {
        $tiff .= pack($short . $short . $long, 0x0112, $type, $count);
        $tiff .= $type === 3
            ? pack($short, $value) . "\0\0"
            : pack($long, $value);
    }
    $payload = "Exif\0\0" . $tiff . pack($long, 0);
    $length = unpack('nlength', $raw, 4)['length'];

    return substr_replace($raw, "\xff\xe1" . pack('n', strlen($payload) + 2) . $payload, 2, $length + 2);
}

test('EXIF orientation cannot be shadowed by duplicate directory entries', function (bool $littleEndian, int $first, int $second): void {
    $raw = processingOrientationTagFixture($littleEndian, [[3, 1, $first], [3, 1, $second]]);
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg'])))
        ->toThrow(ImageProcessingException::class, 'Duplicate JPEG EXIF orientation tag');
})->with([true, false])->with([[1, 6], [6, 1], [1, 1]]);

test('orientation requires one inline TIFF SHORT value', function (bool $littleEndian, int $type, int $count): void {
    $raw = processingOrientationTagFixture($littleEndian, [[$type, $count, 6]]);
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg'])))
        ->toThrow(ImageProcessingException::class, 'Invalid JPEG EXIF orientation tag type or count');
})->with([true, false])->with([[4, 1], [8, 1], [3, 0], [3, 2]]);

test('valid EXIF without an orientation tag uses the original geometry', function (bool $littleEndian): void {
    $raw = processingOrientationTagFixture($littleEndian, []);
    $output = (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg']));
    $decoded = imagecreatefromstring($output);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([40, 24]);
})->with([true, false]);

test('EXIF directory offsets and counts are checked before native parsing', function (string $kind): void {
    $raw = processingOrientationTagFixture(true, [[3, 1, 6]]);
    $raw = match ($kind) {
        'offset before TIFF header' => substr_replace($raw, pack('V', 2), 16, 4),
        'offset outside segment' => substr_replace($raw, pack('V', 0xffffffff), 16, 4),
        'directory entries exceed segment' => substr_replace($raw, pack('v', 0xffff), 20, 2),
    };
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/jpeg'])))
        ->toThrow(ImageProcessingException::class);
})->with(['offset before TIFF header', 'offset outside segment', 'directory entries exceed segment']);


test('native EXIF validation rejects damaged non-orientation metadata despite a valid orientation entry', function (): void {
    $raw = processingOrientationFixture(1, true);
    $tiff = 'II' . pack('vVv', 42, 8, 2)
        . pack('vvVv', 0x0112, 3, 1, 6) . "\0\0"
        . pack('vvVV', 0x010e, 2, 100, 0x7fffffff)
        . pack('V', 0);
    $payload = "Exif\0\0" . $tiff;
    $raw = substr_replace($raw, "\xff\xe1" . pack('n', strlen($payload) + 2) . $payload, 2, unpack('nlength', $raw, 4)['length'] + 2);
    expect(fn() => (new GdProcessor())->process($raw, new ImageProcessingOptions('image/png', ['image/jpeg'])))
        ->toThrow(ImageProcessingException::class);
});
