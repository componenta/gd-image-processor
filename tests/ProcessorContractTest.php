<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageEncodingOptionsInterface;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessorInterface;

test('GD implements the independent processor contract without restricting generic MIME types', function (): void {
    $options = new ImageProcessingOptions('image/jxl', ['image/tiff', 'image/heic']);
    $processor = new GdProcessor();
    expect($processor)->toBeInstanceOf(ImageProcessorInterface::class);
    expect($processor->supports('image/tiff', 'image/jxl'))->toBeFalse();
    expect(fn() => $processor->process('not GD data', $options))
        ->toThrow(ImageProcessingException::class, 'Unsupported GD target image format');
});

test('GD rejects foreign encoding configuration even for its own target format', function (): void {
    $encoding = new class implements ImageEncodingOptionsInterface {
        public string $targetMimeType {
            get => 'image/png';
        }
    };
    $options = new ImageProcessingOptions($encoding, ['image/png']);
    expect(fn() => (new GdProcessor())->process('unused', $options))
        ->toThrow(ImageProcessingException::class, 'Encoding options are not supported');
});

test('source JPEG aliases resolve to the canonical native capability', function (): void {
    $processor = new GdProcessor();
    $expected = $processor->supports('image/jpeg', 'image/png');
    expect($processor->supports(' IMAGE/JPG ', 'image/png'))->toBe($expected);
    expect($processor->supports('image/pjpeg', 'image/png'))->toBe($expected);
});
