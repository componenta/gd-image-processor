<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\Exception\ImageProcessingExceptionInterface;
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
