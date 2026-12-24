<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\Exception\ImageProcessingExceptionInterface;
use PHPUnit\Framework\Assert;
use Componenta\Image\Processing\ImageProcessingOptions;

test('a signature supported by the shared reader is not automatically a GD source format', function (): void {
    $gif = base64_decode('R0lGODdhEAAJAIEAABRaeAAAAAAAAAAAACwAAAAAEAAJAAAIFgABCBxIsKDBgwgTKlzIsKHDhxARBgQAOw==', true);
    $this->expectException(ImageProcessingExceptionInterface::class);
    (new GdProcessor())->process($gif, new ImageProcessingOptions('image/png', ['image/gif']));
});

test('the shared signature preflight does not accept compressed SWF as AVIF', function (): void {
    $this->expectException(ImageProcessingExceptionInterface::class);
    (new GdProcessor())->process("CWS\x09ftypavif" . str_repeat("\0", 64), new ImageProcessingOptions('image/png', ['image/avif']));
});

test('the processor accepts a large legal JPEG header within its configured input budget', function (): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/jpeg', 'image/png')) {
        $this->markTestSkipped('Native JPEG or PNG support unavailable.');
    }
    $image = imagecreatetruecolor(16, 9);
    expect($image)->toBeInstanceOf(GdImage::class);
    ob_start();
    try {
        expect(imagejpeg($image, null, 95))->toBeTrue();
        $jpeg = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }

    // Each APP15 marker contains a legal 16-bit length. The first SOF is
    // intentionally beyond the standalone metadata reader's default budget.
    $segment = "\xff\xef" . pack('n', 65535) . str_repeat('x', 65533);
    $source = substr($jpeg, 0, 2) . str_repeat($segment, 17) . substr($jpeg, 2);
    expect(strlen($source))->toBeGreaterThan(1048576);
    expect((new \Componenta\Image\Metadata\NativeImageMetadataReader())->read($source))->toBeNull();

    $options = new ImageProcessingOptions('image/png', ['image/jpeg']);
    $limits = new \Componenta\Image\Processing\ImageProcessingLimits(maxInputBytes: strlen($source));
    $result = $processor->process($source, $options, $limits);
    $decoded = imagecreatefromstring($result);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([16, 9]);

    try {
        $processor->process($source, $options, new \Componenta\Image\Processing\ImageProcessingLimits(maxInputBytes: strlen($source) - 1));
        Assert::fail('A source exceeding the configured input budget was accepted.');
    } catch (ImageProcessingExceptionInterface $error) {
        Assert::assertStringContainsString('input byte limit', $error->getMessage());
    }
});

test('recognized signatures with unusable metadata fail as processing errors', function (string $bytes, string $mime): void {
    $processor = new GdProcessor();
    if (!$processor->supports($mime, 'image/png')) {
        $this->markTestSkipped('Native codec unavailable.');
    }

    try {
        $processor->process($bytes, new ImageProcessingOptions('image/png', [$mime]));
        Assert::fail('A malformed image header was accepted.');
    } catch (ImageProcessingExceptionInterface $error) {
        Assert::assertStringContainsString('Unable to identify consistent image dimensions and format', $error->getMessage());
    }
})->with([
    'BMP' => ['BM', 'image/bmp'],
    'JPEG' => ["\xff\xd8\xff", 'image/jpeg'],
    'PNG' => ["\x89PNG\r\n\x1a\n", 'image/png'],
    'WebP' => ['RIFF' . pack('V', 4) . 'WEBP', 'image/webp'],
]);
