<?php

declare(strict_types=1);

namespace Componenta\Image\Gd;

use Componenta\Image\Processing\ImageEncodingOptionsInterface;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingOptions;

/** Prepare the format-specific encoding defaults used by GD codecs. */
final class GdCodecOptions
{
    private function __construct() {}

    /**
     * @param list<string> $allowedSourceMimeTypes
     * @return ImageProcessingOptions|null Null when explicit encoding options target a different format.
     */
    public static function create(
        array $allowedSourceMimeTypes,
        string $targetMimeType,
        int $quality,
        ?int $avifSpeed = null,
        ?ImageEncodingOptionsInterface $encodingOptions = null,
        ?ImageGeometryOptions $geometry = null,
    ): ?ImageProcessingOptions {
        if ($encodingOptions !== null && $encodingOptions->targetMimeType !== $targetMimeType) {
            return null;
        }

        $encodingOptions ??= new GdEncodingOptions(
            $targetMimeType,
            quality: $targetMimeType === 'image/png' ? null : $quality,
            compressionLevel: $targetMimeType === 'image/png' ? $quality : null,
            avifSpeed: $avifSpeed,
        );
        return new ImageProcessingOptions($encodingOptions, $allowedSourceMimeTypes, $geometry);
    }
}
