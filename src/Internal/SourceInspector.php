<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\MimeTypeAliases;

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
        $signature = self::sourceSignature($raw);
        if ($signature === null || !in_array($signature->value, $options->allowedSourceMimeTypes, true)) {
            throw new ImageProcessingException('Unsupported source image signature.');
        }
        if (!GdCapabilities::supports($signature, $target)) {
            throw new ImageProcessingException('Source or target image format is unsupported by this GD codec.');
        }
        $info = NativeOperation::run(static fn() => getimagesizefromstring($raw));
        if ($info === false) {
            throw new ImageProcessingException('Unable to identify image dimensions and format.');
        }
        if (MimeTypeAliases::normalize($info['mime']) !== $signature->value) {
            throw new ImageProcessingException('Source image format differs from its signature.');
        }
        $width = $info[0];
        $height = $info[1];
        GeometryLimits::assertDimensions($width, $height, $limits);

        $opaqueRgbPng = false;
        $sparseRleBmp = false;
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
                $sparseRleBmp = BmpStructure::assertComplete($raw, $width, $height);
                break;
        }

        if ($orientation >= 5 && ($height > $limits->maxWidth || $width > $limits->maxHeight)) {
            throw new ImageProcessingException('Oriented image dimensions exceed configured limits.');
        }

        return new SourceImageInfo(
            $signature,
            $width,
            $height,
            $info['bits'] ?? null,
            $orientation,
            $signature === GdImageFormat::Png && $raw[25] === "\x02",
            $opaqueRgbPng,
            $sparseRleBmp,
        );
    }

    /**
     * A narrow preflight, not a complete image detector. PHP's broad image
     * header parser also handles formats such as compressed SWF, which can
     * allocate decompressed data before returning an unsupported MIME type.
     */
    private static function sourceSignature(string $raw): ?GdImageFormat
    {
        return match (true) {
            str_starts_with($raw, "\xff\xd8\xff") => GdImageFormat::Jpeg,
            str_starts_with($raw, "\x89PNG\r\n\x1a\n") => GdImageFormat::Png,
            str_starts_with($raw, 'RIFF') && substr($raw, 8, 4) === 'WEBP' => GdImageFormat::Webp,
            str_starts_with($raw, 'BM') => GdImageFormat::Bmp,
            self::hasAvifFileType($raw) => GdImageFormat::Avif,
            default => null,
        };
    }

    private static function hasAvifFileType(string $raw): bool
    {
        // A malformed SWF must not become eligible merely by placing ftyp
        // at offset four. PHP recognizes the CWS signature before BMFF.
        if (strlen($raw) < 16 || substr($raw, 4, 4) !== 'ftyp' || str_starts_with($raw, 'CWS')) {
            return false;
        }

        $size = unpack('Nsize', $raw, 0)['size'] ?? null;
        $header = 8;
        if ($size === 1) {
            if (strlen($raw) < 24 || (unpack('Nhigh', $raw, 8)['high'] ?? null) !== 0) {
                return false;
            }
            $size = unpack('Nsize', $raw, 12)['size'] ?? null;
            $header = 16;
        }
        if (!is_int($size) || $size < $header + 8 || $size > strlen($raw) || ($size - $header) % 4 !== 0) {
            return false;
        }

        // Only AVIF or AVIF sequence brands are eligible. The minor version
        // field is not a brand; the sequence guard will reject avis later.
        $major = substr($raw, $header, 4);
        if ($major === 'avif' || $major === 'avis') {
            return true;
        }
        for ($offset = $header + 8; $offset < $size; $offset += 4) {
            $brand = substr($raw, $offset, 4);
            if ($brand === 'avif' || $brand === 'avis') {
                return true;
            }
        }

        return false;
    }

}
