<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal {
    function imagecreatefromstring(string $data): \GdImage|false
    {
        return match ($GLOBALS['gdFailure']) {
            'decode' => false,
            'decode-size' => \imagecreatetruecolor(1, 1),
            default => \imagecreatefromstring($data),
        };
    }

    function imagecreatetruecolor(int $width, int $height): \GdImage|false
    {
        return $GLOBALS['gdFailure'] === 'canvas' ? false : \imagecreatetruecolor($width, $height);
    }

    function imagecolorallocate(\GdImage $image, int $red, int $green, int $blue): int|false
    {
        return $GLOBALS['gdFailure'] === 'background' ? false : \imagecolorallocate($image, $red, $green, $blue);
    }

    function imagecolorallocatealpha(\GdImage $image, int $red, int $green, int $blue, int $alpha): int|false
    {
        return $GLOBALS['gdFailure'] === 'alpha' ? false : \imagecolorallocatealpha($image, $red, $green, $blue, $alpha);
    }

    function getimagesizefromstring(string $data): array|false
    {
        return $GLOBALS['gdFailure'] === 'output-header' ? false : \getimagesizefromstring($data);
    }

    function ob_start(?callable $callback = null, int $chunkSize = 0, int $flags = PHP_OUTPUT_HANDLER_STDFLAGS): bool
    {
        return ($GLOBALS['gdFailure'] ?? null) === 'output-open' ? false : \ob_start($callback, $chunkSize, $flags);
    }

    function ob_end_flush(): bool
    {
        return ($GLOBALS['gdFailure'] ?? null) === 'output-flush' ? false : \ob_end_flush();
    }
}

namespace {
    use Componenta\Image\Gd\GdProcessor;
    use Componenta\Image\Gd\Internal\EncodedOutput;
    use Componenta\Image\Processing\Exception\ImageProcessingException;
    use Componenta\Image\Processing\ImageGeometryOptions;
    use Componenta\Image\Processing\ImageProcessingOptions;
    use Componenta\Image\Processing\ImageResize;

    require dirname(__DIR__, 2) . '/vendor/autoload.php';

    $image = imagecreatetruecolor(12, 8);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 10, 20, 30, 60));
    $raw = EncodedOutput::capture(static fn (): bool => imagepng($image));
    $resize = new ImageGeometryOptions(resize: ImageResize::exact(6, 4));
    $processor = new GdProcessor();
    $caller = static function (): never { throw new LogicException('A native diagnostic leaked to the caller.'); };
    set_error_handler($caller, E_WARNING | E_NOTICE);
    try {
        foreach ([
            ['decode', 'image/png', null, 'Failed to decode image.'],
            ['decode-size', 'image/png', null, 'Decoded dimensions differ from the image header.'],
            ['canvas', 'image/jpeg', null, 'Failed to create JPEG canvas.'],
            ['background', 'image/jpeg', null, 'Failed to allocate JPEG background.'],
            ['canvas', 'image/png', $resize, 'Failed to allocate transparent canvas.'],
            ['alpha', 'image/png', $resize, 'Failed to allocate transparent color.'],
            ['output-header', 'image/png', null, 'Encoded image header does not match the requested format and dimensions.'],
            ['output-open', 'image/png', null, 'Unable to open image output buffer.'],
            ['output-flush', 'image/png', null, 'Unable to finalize image output buffer.'],
        ] as [$failure, $target, $geometry, $message]) {
            $GLOBALS['gdFailure'] = $failure;
            $bufferLevel = ob_get_level();
            try {
                $processor->process($raw, new ImageProcessingOptions($target, ['image/png'], geometry: $geometry));
                throw new LogicException('Expected an image processing failure: ' . $failure);
            } catch (ImageProcessingException $error) {
                if ($error->getMessage() !== $message) {
                    throw new LogicException('Incorrect failure category for ' . $failure, previous: $error);
                }
            }
            $previous = set_error_handler(static fn (): bool => true);
            restore_error_handler();
            if ($previous !== $caller) {
                throw new LogicException('Image processing lost the caller error handler.');
            }
            if (ob_get_level() !== $bufferLevel) {
                throw new LogicException('Image processing lost the caller buffer level.');
            }
        }
    } finally {
        restore_error_handler();
    }

    echo "GD failures classified.\n";
}
