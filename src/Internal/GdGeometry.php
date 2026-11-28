<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Processing\ImageResizeMode;
use GdImage;

/** Plans geometry before decoding and applies crop/resize in one native operation. @internal */
final class GdGeometry
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function plan(SourceImageInfo $source, ImageGeometryOptions $options, ImageProcessingLimits $limits): ?GeometryPlan
    {
        $originalWidth = $source->orientation >= 5 ? $source->height : $source->width;
        $originalHeight = $source->orientation >= 5 ? $source->width : $source->height;
        $x = $options->crop->x ?? 0;
        $y = $options->crop->y ?? 0;
        $width = $options->crop->width ?? $originalWidth;
        $height = $options->crop->height ?? $originalHeight;
        if ($x > $originalWidth || $y > $originalHeight
            || $width > $originalWidth - $x || $height > $originalHeight - $y) {
            throw new ImageProcessingException('Crop rectangle exceeds the oriented image dimensions.');
        }

        $outWidth = $width;
        $outHeight = $height;
        $resize = $options->resize;
        if ($resize !== null) {
            if ($resize->mode === ImageResizeMode::Fit) {
                $scale = min($resize->width / $width, $resize->height / $height);
                if (!$resize->allowUpscale) {
                    $scale = min(1.0, $scale);
                }
                $scaledWidth = max(1.0, round($width * $scale));
                $scaledHeight = max(1.0, round($height * $scale));
                // Native GD uses signed int dimensions; check before float-to-int conversion.
                if ($scaledWidth > 2147483647 || $scaledHeight > 2147483647) {
                    throw new ImageProcessingException('Resized image dimensions exceed native limits.');
                }
                $outWidth = min($resize->width, (int) $scaledWidth);
                $outHeight = min($resize->height, (int) $scaledHeight);
            } else {
                $outWidth = $resize->width;
                $outHeight = $resize->height;
                if ($resize->mode === ImageResizeMode::Cover) {
                    $ratio = $outWidth / $outHeight;
                    if ($width / $height > $ratio) {
                        $cropWidth = min($width, max(1, (int) round($height * $ratio)));
                        $x += intdiv($width - $cropWidth, 2);
                        $width = $cropWidth;
                    } else {
                        $cropHeight = min($height, max(1, (int) round($width / $ratio)));
                        $y += intdiv($height - $cropHeight, 2);
                        $height = $cropHeight;
                    }
                }
                if (!$resize->allowUpscale && ($outWidth > $width || $outHeight > $height)) {
                    throw new ImageProcessingException('Requested resize would upscale the image.');
                }
            }
        }

        if ($outWidth > 2147483647 || $outHeight > 2147483647) {
            throw new ImageProcessingException('Resized image dimensions exceed native limits.');
        }
        GeometryLimits::assertDimensions($outWidth, $outHeight, $limits, 'Resized image dimensions exceed configured limits.');

        if ($x === 0 && $y === 0 && $width === $originalWidth && $height === $originalHeight
            && $outWidth === $width && $outHeight === $height) {
            return null;
        }

        return new GeometryPlan($x, $y, $width, $height, $outWidth, $outHeight);
    }

    /** @throws ImageProcessingException */
    public static function apply(GdImage $image, GeometryPlan $plan): GdImage
    {
        $image = GdImagePreparer::prepareForGeometry($image);
        $canvas = GdImagePreparer::transparentCanvas($plan->width, $plan->height);
        if ($plan->width === $plan->sourceWidth && $plan->height === $plan->sourceHeight) {
            NativeOperation::requireSuccess(
                static fn() => imagecopy($canvas, $image, 0, 0, $plan->x, $plan->y, $plan->width, $plan->height),
                'Failed to crop image.',
            );
        } else {
            NativeOperation::requireSuccess(
                static fn() => imagecopyresampled($canvas, $image, 0, 0, $plan->x, $plan->y,
                    $plan->width, $plan->height, $plan->sourceWidth, $plan->sourceHeight),
                'Failed to resize image.',
            );
        }
        return $canvas;
    }
}
