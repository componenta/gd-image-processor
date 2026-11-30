<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\AvifStructure;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Metadata\NativeImageMetadataReader;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingOptions;

function avifFramingBox(string $type, string $payload): string
{
    return pack('N', 8 + strlen($payload)) . $type . $payload;
}

function avifFramingFtyp(string $major = 'avif', string $brands = 'avif'): string
{
    return avifFramingBox('ftyp', $major . pack('N', 0) . $brands);
}

function avifFramingMeta(string $children): string
{
    return avifFramingBox('meta', pack('N', 0) . $children);
}

function avifFramingPrimary(int $id = 1): string
{
    return avifFramingBox('pitm', pack('Nn', 0, $id));
}

function avifFramingProperties(string $properties, string $associations = ''): string
{
    return avifFramingBox('iprp', avifFramingBox('ipco', $properties) . $associations);
}

function avifFramingAssociations(string $payload): string
{
    return avifFramingBox('ipma', $payload);
}

function avifFramingFixture(string $properties, string $associations): string
{
    return avifFramingFtyp() . avifFramingMeta(
        avifFramingPrimary() . avifFramingProperties($properties, avifFramingAssociations($associations)),
    );
}

// Test the bounded structural guard independently of libavif: these deliberately
// malformed BMFF containers need not have decodable AV1 pixel data. Each
// fixture violates a specific box or association invariant.
test('AVIF rejects invalid or ambiguous container framing', function (string $raw, string $reason): void {
    expect(fn () => AvifStructure::assertSupported($raw))
        ->toThrow(ImageProcessingException::class, $reason);
})->with([
    'missing ftyp' => [avifFramingBox('free', ''), 'Missing AVIF file type'],
    'short ftyp payload' => [avifFramingBox('ftyp', 'avif'), 'Invalid AVIF file type'],
    'unaligned compatible brands' => [avifFramingFtyp('avif', 'avifx'), 'Invalid AVIF file type'],
    'animated major brand' => [avifFramingFtyp('avis'), 'Animated AVIF'],
    'animated compatible brand' => [avifFramingFtyp('avif', 'avifavis'), 'Animated AVIF'],
    'ambiguous generic major before movie' => [avifFramingFtyp('mif1') . avifFramingBox('moov', ''), 'explicit still-image major brand'],
    'ambiguous generic major after movie' => [avifFramingBox('moov', '') . avifFramingFtyp('mif1'), 'explicit still-image major brand'],
    'missing full-box metadata header' => [avifFramingFtyp() . avifFramingBox('meta', "\0\0\0"), 'Invalid AVIF metadata box'],
    'unsupported meta version' => [avifFramingFtyp() . avifFramingBox('meta', "\x01\0\0\0"), 'Invalid AVIF metadata box'],
    'duplicate primary item' => [avifFramingFtyp() . avifFramingMeta(avifFramingPrimary() . avifFramingPrimary(2)), 'Duplicate AVIF primary item box'],
    'truncated primary item full box' => [avifFramingFtyp() . avifFramingMeta(avifFramingBox('pitm', "\0\0\0")), 'Truncated AVIF primary item'],
    'unsupported primary item version' => [avifFramingFtyp() . avifFramingMeta(avifFramingBox('pitm', pack('Nn', 0x02000000, 1))), 'Invalid AVIF primary item box'],
    'zero primary item identifier' => [avifFramingFtyp() . avifFramingMeta(avifFramingPrimary(0)), 'Invalid AVIF primary item identifier'],
    'duplicate property containers' => [avifFramingFtyp() . avifFramingMeta(avifFramingBox('iprp', avifFramingBox('ipco', '') . avifFramingBox('ipco', ''))), 'Duplicate AVIF property container'],
    'rotation with no primary item' => [avifFramingFtyp() . avifFramingMeta(avifFramingProperties(avifFramingBox('irot', "\x01"))), 'Missing AVIF primary item'],
    'truncated next box header' => [avifFramingFtyp() . 'short', 'Truncated AVIF box header'],
    'extended length larger than supported range' => [avifFramingFtyp() . pack('Na4NN', 1, 'free', 1, 16), 'Unsupported AVIF extended box length'],
    'box length smaller than header' => [avifFramingFtyp() . pack('Na4', 7, 'free'), 'Invalid AVIF box length'],
    'box length larger than remaining bytes' => [avifFramingFtyp() . pack('Na4', 9, 'free'), 'Invalid AVIF box length'],
]);

test('AVIF rejects association records escaping their declared bounds', function (string $properties, string $associations, string $reason): void {
    expect(fn () => AvifStructure::assertSupported(avifFramingFixture($properties, $associations)))
        ->toThrow(ImageProcessingException::class, $reason);
})->with([
    'missing association entry count' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N', 0), 'Invalid AVIF property associations'],
    'unsupported association version' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2', 0x02000000, 0), 'Unsupported AVIF property association encoding'],
    'unsupported association flags' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2', 2, 0), 'Unsupported AVIF property association encoding'],
    'missing entry association count' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2n', 0, 1, 1), 'Truncated AVIF property association entry'],
    'wide association missing second byte' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2nCC', 1, 1, 1, 1, 0), 'Truncated AVIF property association list'],
    'non-primary item still must reference valid properties' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2nCC', 0, 1, 2, 1, 2), 'Invalid AVIF property index'],
    'truncated primary spatial extent' => [avifFramingBox('ispe', pack('N2', 0, 16)), pack('N2nCC', 0, 1, 1, 1, 1), 'Invalid AVIF spatial extent'],
    'unexpected bytes after zero entries' => [avifFramingBox('ispe', pack('N3', 0, 16, 9)), pack('N2C', 0, 0, 1), 'Invalid AVIF property association length'],
]);

test('terminal box length zero and bounded extended lengths are handled without treating payload as boxes', function (): void {
    $prefix = avifFramingFtyp() . avifFramingMeta(avifFramingBox('idat', 'data'));
    $extended = pack('Na4NN', 1, 'free', 0, 20) . 'data';
    $terminal = pack('Na4', 0, 'mdat') . 'data';
    expect(fn () => AvifStructure::assertSupported($prefix . $extended . $terminal, requireImageData: true))
        ->not->toThrow(ImageProcessingException::class);
    expect(fn () => AvifStructure::assertSupported(avifFramingFtyp() . avifFramingMeta(avifFramingBox('idat', '')), requireImageData: true))
        ->toThrow(ImageProcessingException::class, 'missing its metadata or image data');
});

test('a still-image major brand does not reject movie boxes solely for their presence', function (bool $movieFirst): void {
    $ftyp = avifFramingFtyp();
    $movie = avifFramingBox('moov', '');
    $raw = $movieFirst ? $movie . $ftyp : $ftyp . $movie;
    expect(fn () => AvifStructure::assertSupported($raw))->not->toThrow(ImageProcessingException::class);
})->with([true, false]);

test('processing rejects damaged trailing AVIF boxes despite recognizable header metadata', function (string $tail, string $reason): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/avif', 'image/png')) {
        $this->markTestSkipped('Native AVIF support unavailable.');
    }
    $image = imagecreatetruecolor(16, 9);
    $source = EncodedOutput::capture(static fn (): bool => imageavif($image, null, 80));
    $options = new ImageProcessingOptions('image/png', ['image/avif']);
    $decoded = imagecreatefromstring($processor->process($source, $options));
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([16, 9]);

    $damaged = $source . $tail;
    expect((new NativeImageMetadataReader())->read($damaged)?->dimensions->width)->toBe(16);
    expect(fn () => $processor->process($damaged, $options))->toThrow(ImageProcessingException::class, $reason);
})->with([
    'truncated header' => ['short', 'Truncated AVIF box header'],
    'overlong box' => [pack('Na4', 20, 'free'), 'Invalid AVIF box length'],
    'second ftyp' => [avifFramingFtyp(), 'Duplicate AVIF file type box'],
]);
