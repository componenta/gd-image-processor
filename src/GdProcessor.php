<?php

declare(strict_types=1);

namespace Componenta\Image\Gd;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessorInterface;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Processing\MimeTypeAliases;
use Componenta\Image\Gd\Internal\GdCapabilities;
use Componenta\Image\Gd\Internal\GdDecoder;
use Componenta\Image\Gd\Internal\GdEncoder;
use Componenta\Image\Gd\Internal\GdImagePreparer;
use Componenta\Image\Gd\Internal\GdGeometry;
use Componenta\Image\Gd\Internal\GdImageFormat;
use Componenta\Image\Gd\Internal\SourceInspector;

/** GD-backed processing of static raster image bytes. */
final class GdProcessor implements ImageProcessorInterface
{
    #[\Override]
    public function supports(string $sourceMimeType, string $targetMimeType): bool
    {
        $source = GdImageFormat::tryFrom(MimeTypeAliases::normalize($sourceMimeType));
        $target = GdImageFormat::tryFrom($targetMimeType);
        return $source !== null && $target !== null && GdCapabilities::supports($source, $target);
    }

    /** @throws ImageProcessingException */
    #[\Override]
    public function process(
        string $raw,
        ImageProcessingOptions $options,
        ImageProcessingLimits $limits = new ImageProcessingLimits(),
    ): string {
        $target = GdImageFormat::tryFrom($options->targetMimeType);
        if ($target === null || !$target->canEncode()) {
            throw new ImageProcessingException('Unsupported GD target image format.');
        }
        $encoding = $options->encodingOptions;
        if ($encoding === null) {
            $encoding = new GdEncodingOptions($target->value);
        } elseif (!$encoding instanceof GdEncodingOptions || $encoding->targetMimeType !== $target->value) {
            throw new ImageProcessingException('Encoding options are not supported by the GD processor.');
        }
        $source = SourceInspector::inspect($raw, $options, $target, $limits);
        $plan = $options->geometry === null ? null : GdGeometry::plan($source, $options->geometry, $limits);
        if ($plan !== null && !GdCapabilities::supportsGeometry($plan)) {
            throw new ImageProcessingException('Native image geometry operations are unavailable.');
        }
        if ($encoding->lossless && !defined('IMG_WEBP_LOSSLESS')) {
            throw new ImageProcessingException('Native lossless WebP encoding is unavailable.');
        }
        $image = GdDecoder::decode($raw, $source);
        if ($source->orientation !== 1) {
            $image = GdImagePreparer::orientJpeg($image, $source->orientation);
        }
        if ($plan !== null) {
            $image = GdImagePreparer::prepareForGeometry($image);
            $image = GdGeometry::apply($image, $plan);
        }
        $image = GdImagePreparer::prepare($image, $source, $encoding, $plan !== null);
        return GdEncoder::encode($image, $encoding, $limits);
    }
}
