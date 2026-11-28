<?php

declare(strict_types=1);

namespace Componenta\Image\Gd;

use Componenta\Image\Gd\Internal\GdImageFormat;
use Componenta\Image\Processing\ImageEncodingOptionsInterface;
use Componenta\Image\Processing\RgbColor;
use InvalidArgumentException;

/** Encoding options understood by the GD implementation. */
final readonly class GdEncodingOptions implements ImageEncodingOptionsInterface
{
    /**
     * @throws InvalidArgumentException
     */
    public function __construct(
        public string $targetMimeType,
        public ?int $quality = null,
        public ?int $compressionLevel = null,
        public ?int $avifSpeed = null,
        public bool $lossless = false,
        public ?RgbColor $jpegBackground = null,
    ) {
        $target = GdImageFormat::tryFrom($targetMimeType);
        if ($target === null || !$target->canEncode()) {
            throw new InvalidArgumentException('Unsupported target image format.');
        }
        if ($quality !== null && ($target === GdImageFormat::Png || $quality < 0 || $quality > 100)) {
            throw new InvalidArgumentException('Lossy quality must be between 0 and 100 and is not available for PNG.');
        }
        if ($compressionLevel !== null && ($target !== GdImageFormat::Png || $compressionLevel < 0 || $compressionLevel > 9)) {
            throw new InvalidArgumentException('Compression level must be between 0 and 9 and is only available for PNG.');
        }
        if ($avifSpeed !== null && ($target !== GdImageFormat::Avif || $avifSpeed < 0 || $avifSpeed > 10)) {
            throw new InvalidArgumentException('AVIF speed must be between 0 and 10 and is only available for AVIF.');
        }
        if ($lossless && ($target !== GdImageFormat::Webp || $quality !== null)) {
            throw new InvalidArgumentException('Lossless mode is only available for WebP and cannot be combined with lossy quality.');
        }
        if ($jpegBackground !== null && $target !== GdImageFormat::Jpeg) {
            throw new InvalidArgumentException('A JPEG background is only available for JPEG output.');
        }
    }
}
