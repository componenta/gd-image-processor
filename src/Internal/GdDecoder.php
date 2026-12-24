<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use GdImage;

/** @internal */
final class GdDecoder
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function decode(string $raw, SourceImageInfo $source): GdImage
    {
        if ($source->format === GdImageFormat::Bmp) {
            $raw = BmpStructure::prepareForDecode($raw, $source->correctedBmpRasterSize);
        }
        $image = NativeOperation::run(static fn() => imagecreatefromstring($raw));
        if (!$image instanceof GdImage) {
            throw new ImageProcessingException('Failed to decode image.');
        }
        if (imagesx($image) !== $source->width || imagesy($image) !== $source->height) {
            throw new ImageProcessingException('Decoded dimensions differ from the image header.');
        }
        return $image;
    }
}
