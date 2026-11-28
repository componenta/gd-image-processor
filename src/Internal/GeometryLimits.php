<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingLimits;

/** @internal */
final class GeometryLimits
{
    private function __construct() {}

    public static function assertDimensions(int $width, int $height, ImageProcessingLimits $limits, string $message = 'Image dimensions exceed configured limits.'): void
    {
        if ($width < 1 || $height < 1 || $width > $limits->maxWidth || $height > $limits->maxHeight
            || $height > intdiv($limits->maxPixels, $width)) {
            throw new ImageProcessingException($message);
        }
    }
}
