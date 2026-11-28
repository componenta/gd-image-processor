<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use GdImage;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\MimeTypeAliases;

/** @internal */
final class GdEncoder
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function encode(GdImage $image, GdEncodingOptions $options, ImageProcessingLimits $limits): string
    {
        $target = GdImageFormat::from($options->targetMimeType);
        $quality = $options->quality ?? ($target === GdImageFormat::Jpeg ? 82 : 80);
        $compressionLevel = $options->compressionLevel ?? 6;
        $avifSpeed = $options->avifSpeed;
        $encoded = EncodedOutput::capture(static fn(): bool => NativeOperation::run(static fn(): bool => match ($target) {
            GdImageFormat::Jpeg => imagejpeg($image, null, $quality),
            GdImageFormat::Png => imagepng($image, null, $compressionLevel),
            GdImageFormat::Webp => imagewebp($image, null, $options->lossless ? IMG_WEBP_LOSSLESS : $quality),
            GdImageFormat::Avif => imageavif($image, null, $quality, $avifSpeed ?? -1),
            GdImageFormat::Bmp => throw new ImageProcessingException('Unsupported encoding format.'),
        }), $limits->maxOutputBytes);
        $output = NativeOperation::run(static fn() => getimagesizefromstring($encoded));
        if ($output === false || MimeTypeAliases::normalize($output['mime']) !== $target->value
            || $output[0] !== imagesx($image) || $output[1] !== imagesy($image)) {
            throw new ImageProcessingException('Encoded image header does not match the requested format and dimensions.');
        }
        EncodedImageStructure::assertComplete($encoded, $target);
        return $encoded;
    }
}
