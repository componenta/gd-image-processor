<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\AvifStructure;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingOptions;

function avifExtentBox(string $type, string $payload): string
{
    return pack('N', strlen($payload) + 8) . $type . $payload;
}

function avifExtentFixture(string $properties, string $associations): string
{
    return avifExtentBox('ftyp', 'avif' . pack('N', 0) . 'avif')
        . avifExtentBox('meta', pack('N', 0)
            . avifExtentBox('pitm', pack('Nn', 0, 1))
            . avifExtentBox('iprp', avifExtentBox('ipco', $properties) . $associations));
}

test('AVIF primary dimensions cannot be shadowed by a second associated spatial extent', function (): void {
    // Independently encoded 16x8 AVIF with an 8x8 clean aperture. A second
    // 8x8 ispe was appended and associated last with the same primary item;
    // container lengths and the iloc extent offset are adjusted accordingly.
    $raw = base64_decode('AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUEAAAEpbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAAB5pbG9jAAAAAEQAAAEAAQAAAAEAAAFRAAAATwAAAChpaW5mAAAAAAABAAAAGmluZmUCAAAAAAEAAGF2MDFDb2xvcgAAAACoaXBycAAAAIdpcGNvAAAAFGlzcGUAAAAAAAAAEAAAAAgAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBIAAAAAAAE2NvbHJuY2x4AAEADQAGgAAAAChjbGFwAAAACAAAAAEAAAAIAAAAAQAAAAAAAAABAAAAAAAAAAEAAAAUaXNwZQAAAAAAAAAIAAAACAAAABlpcG1hAAAAAAAAAAEAAQYBAoMEhQYAAABXbWRhdBIACgg4DL+wgIaDSDJBEAAAtvwyikVH7+0AB73AnNxypFImajXPS+umIIyk8TKWPYbPDkNJ04dHSgtoF34/iWgREYmq8uH/Zv/8rnpVgPg=', true);
    expect($raw)->toBeString();
    expect(fn() => AvifStructure::assertSupported($raw))
        ->toThrow(ImageProcessingException::class, 'Duplicate AVIF primary item spatial extent');
    $processor = new GdProcessor();
    if (!$processor->supports('image/avif', 'image/png')) {
        $this->markTestSkipped('Native AVIF codec unavailable.');
    }
    expect(getimagesizefromstring($raw)['mime'])->toBe('image/avif');
    expect(fn() => $processor->process($raw, new ImageProcessingOptions('image/png', ['image/avif'])))
        ->toThrow(ImageProcessingException::class, 'Duplicate AVIF primary item spatial extent');
});

test('AVIF rejects duplicate primary extents even without display transformations', function (string $associations): void {
    $properties = avifExtentBox('ispe', pack('N3', 0, 16, 8))
        . avifExtentBox('ispe', pack('N3', 0, 8, 8));
    $raw = avifExtentFixture($properties, avifExtentBox('ipma', pack('N2nC', 0, 1, 1, 2) . $associations));
    expect(fn() => AvifStructure::assertSupported($raw))
        ->toThrow(ImageProcessingException::class, 'Duplicate AVIF primary item spatial extent');
})->with(["\x01\x02", "\x01\x01"]);

test('AVIF rejects repeated primary associations across entries and boxes', function (bool $separate): void {
    $properties = avifExtentBox('ispe', pack('N3', 0, 16, 8));
    $entry = pack('nCC', 1, 1, 1);
    $associations = $separate
        ? avifExtentBox('ipma', pack('N2', 0, 1) . $entry)
            . avifExtentBox('ipma', pack('N2NC', 0x01000000, 1, 1, 1) . "\x01")
        : avifExtentBox('ipma', pack('N2', 0, 2) . $entry . $entry);
    expect(fn() => AvifStructure::assertSupported(avifExtentFixture($properties, $associations)))
        ->toThrow(ImageProcessingException::class, 'Duplicate AVIF primary item associations');
})->with([true, false]);

test('AVIF retains distinct spatial extents on different items and unused properties', function (): void {
    $properties = avifExtentBox('ispe', pack('N3', 0, 16, 8))
        . avifExtentBox('ispe', pack('N3', 0, 8, 8))
        . avifExtentBox('ispe', pack('N3', 0, 32, 32));
    $associations = avifExtentBox('ipma', pack('N2', 0, 2) . pack('nCC', 1, 1, 1) . pack('nCC', 2, 1, 2));
    AvifStructure::assertSupported(avifExtentFixture($properties, $associations));
    expect(true)->toBeTrue();
});
