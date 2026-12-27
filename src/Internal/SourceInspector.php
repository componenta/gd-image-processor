<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Metadata\Exception\ImageMetadataExceptionInterface;
use Componenta\Image\Metadata\ImageSignature;
use Componenta\Image\Metadata\NativeImageMetadataReader;

use function in_array;

/** Signature preflight, bounded header/structure checks and orientation. @internal */
final class SourceInspector
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function inspect(string $raw, ImageProcessingOptions $options, GdImageFormat $target, ImageProcessingLimits $limits): SourceImageInfo
    {
        if (strlen($raw) > $limits->maxInputBytes) {
            throw new ImageProcessingException('Image source exceeds the input byte limit.');
        }
        $signature = GdImageFormat::tryFrom(ImageSignature::detect($raw)->value ?? '');
        if ($signature === null || !in_array($signature->value, $options->allowedSourceMimeTypes, true)) {
            throw new ImageProcessingException('Unsupported source image signature.');
        }
        if (!GdCapabilities::supports($signature, $target)) {
            throw new ImageProcessingException('Source or target image format is unsupported by this GD codec.');
        }
        try {
            // GD previously inspected the complete bounded source, not the
            // standalone reader's default one-megabyte prefix.
            $metadata = (new NativeImageMetadataReader($limits->maxInputBytes))->read($raw);
        } catch (ImageMetadataExceptionInterface $error) {
            throw new ImageProcessingException('Unable to inspect source image metadata.', previous: $error);
        }
        if ($metadata === null) {
            // Report the codec-specific container failure where the structure supplies one.
            if ($signature === GdImageFormat::Bmp) {
                BmpStructure::diagnoseRejectedHeader($raw);
            } elseif ($signature === GdImageFormat::Avif) {
                AvifStructure::assertSupported($raw);
            }
        }
        if ($metadata === null || $metadata->mimeType->value !== $signature->value) {
            throw new ImageProcessingException('Unable to identify consistent image dimensions and format.');
        }
        $width = $metadata->dimensions->width;
        $height = $metadata->dimensions->height;
        GeometryLimits::assertDimensions($width, $height, $limits);

        $opaqueRgbPng = false;
        $sparseRleBmp = false;
        $correctedBmpRasterSize = null;
        $orientation = 1;
        switch ($signature) {
            case GdImageFormat::Jpeg:
                $tiff = JpegStructure::inspect($raw);
                if ($tiff !== null) {
                    $orientation = NativeOperation::run(static fn(): int => JpegOrientation::readTiff($tiff));
                }
                break;
            case GdImageFormat::Png:
                $opaqueRgbPng = PngStructure::assertSupported($raw, preserveBitDepth: $target === GdImageFormat::Png);
                break;
            case GdImageFormat::Webp:
                WebpStructure::assertStatic($raw);
                break;
            case GdImageFormat::Avif:
                AvifStructure::assertSupported($raw);
                break;
            case GdImageFormat::Bmp:
                [$sparseRleBmp, $correctedBmpRasterSize] = BmpStructure::assertComplete($raw, $width, $height);
                break;
        }

        if ($orientation >= 5 && ($height > $limits->maxWidth || $width > $limits->maxHeight)) {
            throw new ImageProcessingException('Oriented image dimensions exceed configured limits.');
        }

        return new SourceImageInfo(
            $signature,
            $width,
            $height,
            $metadata->bitsPerPixel,
            $orientation,
            $signature === GdImageFormat::Png && $raw[25] === "\x02",
            $opaqueRgbPng,
            $sparseRleBmp,
            $correctedBmpRasterSize,
        );
    }
}
