<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\RgbColor;
use GdImage;

use function in_array;

/** GD pixel representation and orientation preparation. @internal */
final class GdImagePreparer
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function prepare(GdImage $image, SourceImageInfo $source, GdEncodingOptions $options, bool $geometryChanged): GdImage
    {
        $target = GdImageFormat::from($options->targetMimeType);
        if ($target === GdImageFormat::Jpeg && $source->format !== GdImageFormat::Jpeg) {
            // RGB PNG without a transparency chunk and 24-bit BMP have only
            // opaque pixels. Crop/resize also introduces no transparent margin.
            // Avoid allocating and copying a full-size JPEG canvas for them.
            if ($source->opaqueRgbPng || ($source->format === GdImageFormat::Bmp && $source->bitsPerPixel === 24)) {
                return $image;
            }
            return self::flatten($image, $options->jpegBackground);
        }
        if ($target === GdImageFormat::Webp || $target === GdImageFormat::Avif) {
            if (!imageistruecolor($image)) {
                NativeOperation::requireSuccess(static fn() => imagepalettetotruecolor($image), 'Failed to convert image palette.');
            } elseif (imagecolortransparent($image) >= 0) {
                // WebP and AVIF require actual alpha samples, not a truecolor key.
                $image = self::expandColorKey($image);
            }
            self::preserveAlpha($image);
        } elseif ($target === GdImageFormat::Png && $source->format === GdImageFormat::Png) {
            self::preparePng($image, $source->opaqueRgbPng || ($source->rgbPng && !$geometryChanged));
        } elseif ($target === GdImageFormat::Png && $source->sparseRleBmp) {
            // GD's RLE reader leaves skipped pixels at palette index zero,
            // but may mark that index unused. Its PNG encoder then drops it.
            if (!imageistruecolor($image)) {
                NativeOperation::requireSuccess(static fn() => imagepalettetotruecolor($image), 'Failed to convert sparse BMP palette.');
            }
            NativeOperation::requireSuccess(static fn() => imagesavealpha($image, false), 'Failed to configure opaque BMP output.');
        } elseif ($target === GdImageFormat::Png && imageistruecolor($image)) {
            if ($source->format === GdImageFormat::Jpeg || ($source->format === GdImageFormat::Bmp && $source->bitsPerPixel === 24)) {
                NativeOperation::requireSuccess(static fn() => imagesavealpha($image, false), 'Failed to configure opaque PNG encoding.');
            } elseif (imagecolortransparent($image) >= 0) {
                NativeOperation::requireSuccess(static fn() => imagesavealpha($image, false), 'Failed to preserve PNG color key.');
            } else {
                self::preserveAlpha($image);
            }
        }

        return $image;
    }

    /** @throws ImageProcessingException */
    public static function orientJpeg(GdImage $image, int $orientation): GdImage
    {
        if ($orientation === 3) {
            NativeOperation::requireSuccess(static fn() => imageflip($image, IMG_FLIP_BOTH), 'Failed to rotate JPEG orientation.');
            return $image;
        }
        if (in_array($orientation, [2, 5, 7], true)) {
            NativeOperation::requireSuccess(static fn() => imageflip($image, IMG_FLIP_HORIZONTAL), 'Failed to mirror JPEG orientation.');
        } elseif ($orientation === 4) {
            NativeOperation::requireSuccess(static fn() => imageflip($image, IMG_FLIP_VERTICAL), 'Failed to mirror JPEG orientation.');
        }
        $angle = match ($orientation) {
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = NativeOperation::run(static fn() => imagerotate($image, $angle, 0));
        if (!$rotated instanceof GdImage) {
            throw new ImageProcessingException('Failed to rotate JPEG orientation.');
        }

        return $rotated;
    }

    /** @throws ImageProcessingException */
    private static function flatten(GdImage $source, ?RgbColor $color): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = NativeOperation::run(static fn() => imagecreatetruecolor($width, $height));
        if (!$canvas instanceof GdImage) {
            throw new ImageProcessingException('Failed to create JPEG canvas.');
        }
        $background = NativeOperation::run(static fn() => imagecolorallocate($canvas, $color->red ?? 255, $color->green ?? 255, $color->blue ?? 255));
        if ($background === false) {
            throw new ImageProcessingException('Failed to allocate JPEG background.');
        }
        NativeOperation::requireSuccess(static fn() => imagefill($canvas, 0, 0, $background), 'Failed to fill JPEG canvas.');
        NativeOperation::requireSuccess(static fn() => imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height), 'Failed to flatten JPEG transparency.');

        return $canvas;
    }

    /** @throws ImageProcessingException */
    private static function expandColorKey(GdImage $source): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $canvas = self::transparentCanvas($width, $height);
        NativeOperation::requireSuccess(static fn() => imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height), 'Failed to expand color-key transparency.');

        return $canvas;
    }

    /** @throws ImageProcessingException */
    public static function prepareForGeometry(GdImage $image): GdImage
    {
        if (!imageistruecolor($image)) {
            NativeOperation::requireSuccess(static fn() => imagepalettetotruecolor($image), 'Failed to convert image palette.');
        } elseif (imagecolortransparent($image) >= 0) {
            $image = self::expandColorKey($image);
        }
        self::preserveAlpha($image);
        return $image;
    }

    /** @throws ImageProcessingException */
    public static function transparentCanvas(int $width, int $height): GdImage
    {
        if ($width < 1 || $height < 1) {
            throw new ImageProcessingException('Invalid transparent canvas dimensions.');
        }
        $canvas = NativeOperation::run(static fn() => imagecreatetruecolor($width, $height));
        if (!$canvas instanceof GdImage) {
            throw new ImageProcessingException('Failed to allocate transparent canvas.');
        }
        self::preserveAlpha($canvas);
        $transparent = NativeOperation::run(static fn() => imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        if ($transparent === false) {
            throw new ImageProcessingException('Failed to allocate transparent color.');
        }
        NativeOperation::requireSuccess(static fn() => imagefill($canvas, 0, 0, $transparent), 'Failed to fill transparent canvas.');
        return $canvas;
    }

    /** @throws ImageProcessingException */
    private static function preparePng(GdImage $image, bool $rgbSource): void
    {
        $key = imagecolortransparent($image);
        if (imageistruecolor($image)) {
            if ($rgbSource || $key >= 0) {
                // Preserve the RGB representation, including an optional tRNS
                // color key, rather than introducing a redundant alpha channel.
                NativeOperation::requireSuccess(static fn() => imagesavealpha($image, false), 'Failed to preserve PNG RGB representation.');
            } else {
                self::preserveAlpha($image);
            }

            return;
        }
        if ($key < 0) {
            return;
        }
        // GD's grayscale PNG decoder can store tRNS solely as a palette
        // transparent index. The palette PNG encoder uses per-entry alpha.
        $color = NativeOperation::run(static fn() => imagecolorsforindex($image, $key));
        if ($color['alpha'] !== 127) {
            NativeOperation::run(static function () use ($image, $key, $color): void {
                imagecolorset($image, $key, $color['red'], $color['green'], $color['blue'], 127);
            });
            if (NativeOperation::run(static fn() => imagecolorsforindex($image, $key))['alpha'] !== 127) {
                throw new ImageProcessingException('Failed to preserve PNG palette transparency.');
            }
        }
    }

    /** @throws ImageProcessingException */
    private static function preserveAlpha(GdImage $image): void
    {
        NativeOperation::requireSuccess(static fn() => imagealphablending($image, false), 'Failed to configure alpha blending.');
        NativeOperation::requireSuccess(static fn() => imagesavealpha($image, true), 'Failed to preserve alpha channel.');
    }

}
