<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessingLimits;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\Internal\EncodedOutput;
use Componenta\Image\Gd\Internal\WebpStructure;

function webpFramingFixture(): string
{
    $image = imagecreatetruecolor(32, 24);
    imagefilledrectangle($image, 0, 0, 15, 23, imagecolorallocate($image, 30, 60, 220));

    return EncodedOutput::capture(static fn(): bool => imagewebp($image, null, 80));
}

function webpFramingAppend(string $raw, string $tail): string
{
    // The added bytes are part of the declared RIFF container, not trailing data.
    return 'RIFF' . pack('V', strlen($raw) + strlen($tail) - 8) . substr($raw, 8) . $tail;
}

test('WebP rejects incomplete RIFF framing even after valid image data', function (string $kind): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    $raw = webpFramingFixture();
    $source = match ($kind) {
        'declared bytes missing' => 'RIFF' . pack('V', strlen($raw) + 32) . substr($raw, 8),
        'partial chunk header' => webpFramingAppend($raw, 'EXIF'),
        'chunk exceeds RIFF boundary' => webpFramingAppend($raw, 'EXIF' . pack('V', 100) . 'data'),
        'missing padding' => webpFramingAppend($raw, 'JUNK' . pack('V', 1) . 'x'),
        'nonzero padding' => webpFramingAppend($raw, 'JUNK' . pack('V', 1) . 'xy'),
        'empty RIFF with trailing pixels' => 'RIFF' . pack('V', 4) . substr($raw, 8),
    };
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp'])))->toThrow(ImageProcessingException::class);
})->with([
    'declared bytes missing', 'partial chunk header', 'chunk exceeds RIFF boundary',
    'missing padding', 'nonzero padding', 'empty RIFF with trailing pixels',
]);

test('WebP accepts complete padded chunks and ignores bytes after the declared RIFF envelope', function (string $kind): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    $raw = webpFramingFixture();
    $source = match ($kind) {
        'plain' => $raw,
        'even chunk' => webpFramingAppend($raw, 'JUNK' . pack('V', 2) . 'xy'),
        'odd chunk with padding' => webpFramingAppend($raw, 'JUNK' . pack('V', 1) . "x\0"),
        'trailing bytes' => $raw . 'EXIF' . pack('V', 100) . 'ignored',
    };
    $result = (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp']));
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([32, 24]);
})->with(['plain', 'even chunk', 'odd chunk with padding', 'trailing bytes']);


function webpStructureChunk(string $type, string $data): string
{
    return $type . pack('V', strlen($data)) . $data . ((strlen($data) & 1) !== 0 ? "\0" : '');
}

function webpStructureContainer(string $chunks): string
{
    return 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks;
}

test('WebP framing distinguishes an invalid signature from a truncated chunk', function (): void {
    expect(fn () => WebpStructure::assertStatic('RIFF' . pack('V', 4) . 'WAVE'))
        ->toThrow(ImageProcessingException::class, 'Invalid WebP container header.');
    expect(fn () => WebpStructure::assertStatic(webpStructureContainer('VP8 ' . "\x01\x00")))
        ->toThrow(ImageProcessingException::class, 'Truncated WebP chunk header.');
});

test('WebP extended animation flag is rejected in the still-image reader', function (): void {
    $header = webpStructureChunk('VP8X', "\x02" . str_repeat("\0", 9));
    expect(fn () => WebpStructure::assertStatic(webpStructureContainer($header)))
        ->toThrow(ImageProcessingException::class, 'Animated WebP is not supported.');
});

/** Extract one complete still-image bitstream, including its RIFF padding. */
function webpStructureBitstream(string $raw): string
{
    for ($offset = 12; $offset + 8 <= strlen($raw);) {
        $type = substr($raw, $offset, 4);
        $length = unpack('Vlength', $raw, $offset + 4)['length'];
        $span = 8 + $length + ($length & 1);
        if ($type === 'VP8 ' || $type === 'VP8L') {
            return substr($raw, $offset, $span);
        }
        $offset += $span;
    }

    throw new RuntimeException('Fixture has no image bitstream.');
}

function webpStructureExtendedHeader(): string
{
    return webpStructureChunk('VP8X', "\0\0\0\0\x1f\0\0\x17\0\0");
}

test('WebP still-image structure rejects ambiguous reconstruction chunks', function (string $kind, string $message): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    $bitstream = webpStructureBitstream(webpFramingFixture());
    $header = webpStructureExtendedHeader();
    $source = webpStructureContainer(match ($kind) {
        'duplicate bitstream' => $bitstream . $bitstream,
        'duplicate extended header' => $header . $header . $bitstream,
        'late extended header' => $bitstream . $header,
        'short extended header' => webpStructureChunk('VP8X', "\0") . $bitstream,
        'unflagged frame' => $header . $bitstream . webpStructureChunk('ANMF', str_repeat("\0", 6) . "\x1f\0\0\x17\0\0\x01\0\0\0" . $bitstream),
        'missing image' => $header,
    });

    expect(fn() => WebpStructure::assertStatic($source))->toThrow(ImageProcessingException::class, $message);
    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp'])))->toThrow(ImageProcessingException::class);
})->with([
    ['duplicate bitstream', 'Multiple WebP image bitstreams'],
    ['duplicate extended header', 'Invalid or duplicate WebP extended header'],
    ['late extended header', 'Invalid or duplicate WebP extended header'],
    ['short extended header', 'Invalid or duplicate WebP extended header'],
    ['unflagged frame', 'Animated WebP'],
    ['missing image', 'Missing WebP image bitstream'],
]);

test('WebP still-image guard ignores unflagged animation control and permits valid lossless bitstreams', function (): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    $raw = webpFramingFixture();
    $bitstream = webpStructureBitstream($raw);
    // Section 2.7.1.1: ANIM alone is ignored when the animation flag is clear.
    $source = webpStructureContainer(webpStructureExtendedHeader() . webpStructureChunk('ANIM', str_repeat("\0", 6)) . $bitstream);
    WebpStructure::assertStatic($source);
    expect(imagecreatefromstring((new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp']))))->toBeInstanceOf(GdImage::class);

    $image = imagecreatetruecolor(32, 24);
    $lossless = EncodedOutput::capture(static fn(): bool => imagewebp($image, null, IMG_WEBP_LOSSLESS));
    WebpStructure::assertStatic($lossless);
    expect(imagecreatefromstring((new GdProcessor())->process($lossless, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp']))))->toBeInstanceOf(GdImage::class);
});


/** @return array{string, string, string, string} */
function webpExplicitAlphaFixture(): array
{
    $bitstream = webpStructureBitstream(webpFramingFixture());
    $header = webpStructureChunk('VP8X', "\x10\0\0\0\x1f\0\0\x17\0\0");
    // Uncompressed eight-bit alpha samples: left half transparent, right opaque.
    $samples = str_repeat(str_repeat("\0", 16) . str_repeat("\xff", 16), 24);
    $alpha = webpStructureChunk('ALPH', "\0" . $samples);
    $opaque = webpStructureChunk('ALPH', "\0" . str_repeat("\xff", 32 * 24));

    return [$header, $alpha, $opaque, $bitstream];
}

test('WebP rejects duplicate and late alpha chunks rather than discarding transparency', function (string $kind): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    [$header, $alpha, $opaque, $bitstream] = webpExplicitAlphaFixture();
    $source = webpStructureContainer(match ($kind) {
        'duplicate alpha' => $header . $alpha . $opaque . $bitstream,
        'late alpha' => $header . $bitstream . $alpha,
        'second alpha after pixels' => $header . $alpha . $bitstream . $opaque,
    });

    expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp'])))
        ->toThrow(ImageProcessingException::class);
})->with(['duplicate alpha', 'late alpha', 'second alpha after pixels']);

test('WebP preserves valid alpha with metadata before or after reconstruction chunks', function (): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    [$header, $alpha, , $bitstream] = webpExplicitAlphaFixture();
    $source = webpStructureContainer($header . webpStructureChunk('JUNK', 'before') . $alpha . $bitstream . webpStructureChunk('JUNK', 'after'));
    $decoded = imagecreatefromstring((new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/webp'])));
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect(imagecolorsforindex($decoded, imagecolorat($decoded, 4, 12))['alpha'])->toBe(127);
    expect(imagecolorsforindex($decoded, imagecolorat($decoded, 28, 12))['alpha'])->toBe(0);
});


test('WebP rejects conflicting or incomplete reconstruction alpha framing', function (string $kind): void {
    if (!(new GdProcessor())->supports('image/webp', 'image/png')) {
        $this->markTestSkipped('WebP decoding unavailable.');
    }
    [$header, $alpha, , $bitstream] = webpExplicitAlphaFixture();
    $image = imagecreatetruecolor(32, 24);
    $lossless = webpStructureBitstream(EncodedOutput::capture(static fn(): bool => imagewebp($image, null, IMG_WEBP_LOSSLESS)));
    $source = webpStructureContainer(match ($kind) {
        'without extended header' => $alpha . $bitstream,
        'before extended header' => $alpha . $header . $bitstream,
        'empty alpha' => $header . webpStructureChunk('ALPH', '') . $bitstream,
        'alpha with lossless bitstream' => $header . $alpha . $lossless,
    });
    expect(fn() => WebpStructure::assertStatic($source))->toThrow(ImageProcessingException::class);
})->with(['without extended header', 'before extended header', 'empty alpha', 'alpha with lossless bitstream']);
