<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

use function str_ends_with;

/** Check the output envelope; GD's success flag and the size header alone are insufficient. @internal */
final class EncodedImageStructure
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function assertComplete(string $raw, GdImageFormat $target): void
    {
        switch ($target) {
            case GdImageFormat::Jpeg:
                // GD emits a single JPEG ending exactly at EOI.
                if (!str_ends_with($raw, "\xff\xd9")) {
                    throw new ImageProcessingException('Encoded JPEG is missing its end marker.');
                }
                return;
            case GdImageFormat::Png:
                // IEND has length zero and a constant CRC.
                if (!str_ends_with($raw, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")) {
                    throw new ImageProcessingException('Encoded PNG is missing its complete end chunk.');
                }
                return;
            case GdImageFormat::Webp:
                if (strlen($raw) < 12 || (unpack('Vsize', $raw, 4)['size'] ?? null) !== strlen($raw) - 8) {
                    throw new ImageProcessingException('Encoded WebP does not match its declared size.');
                }
                WebpStructure::assertStatic($raw);
                return;
            case GdImageFormat::Avif:
                AvifStructure::assertSupported($raw, requireImageData: true);
                return;
            case GdImageFormat::Bmp:
                throw new ImageProcessingException('Unsupported encoding format.');
        }
    }
}
