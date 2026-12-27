<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

use function str_starts_with;
use function substr;

/** Bounded PNG framing and static-image guard, not a replacement for libpng. @internal */
final class PngStructure
{
    private function __construct() {}

    /** Returns true for verified opaque RGB PNG framing. @throws ImageProcessingException */
    public static function assertSupported(string $raw, bool $preserveBitDepth): bool
    {
        $size = strlen($raw);
        // The signature and the complete first IHDR chunk occupy 33 bytes.
        if ($size < 33 || !str_starts_with($raw, "\x89PNG\r\n\x1a\n")
            || substr($raw, 8, 8) !== "\0\0\0\x0dIHDR") {
            throw new ImageProcessingException('Invalid PNG image header.');
        }

        $bitDepth = ord($raw[24]);
        $colorType = ord($raw[25]);
        $hasData = false;
        $dataEnded = false;
        $hasPalette = false;
        $hasColorKey = false;
        for ($offset = 33; $offset <= $size - 12;) {
            $length = unpack('Nlength', $raw, $offset)['length'] ?? null;
            if (!is_int($length) || $length < 0 || $length > $size - $offset - 12) {
                throw new ImageProcessingException('Invalid PNG chunk length.');
            }

            $type = substr($raw, $offset + 4, 4);
            if ($type === 'acTL' || $type === 'fcTL' || $type === 'fdAT') {
                // Reject frame chunks even when malformed APNG omits or misplaces acTL.
                throw new ImageProcessingException('Animated PNG is not supported.');
            }
            if ($type === 'IHDR') {
                throw new ImageProcessingException('Duplicate PNG image header.');
            }
            if ($hasData && $type !== 'IDAT') {
                $dataEnded = true;
            }
            if ($type === 'IDAT') {
                if ($dataEnded || ($colorType === 3 && !$hasPalette)) {
                    throw new ImageProcessingException('Invalid PNG image data order.');
                }
                $hasData = true;
            } elseif ($type === 'PLTE') {
                if ($hasPalette || $hasData || $hasColorKey || $colorType === 0 || $colorType === 4) {
                    throw new ImageProcessingException('Invalid or duplicate PNG palette chunk.');
                }
                $hasPalette = true;
            } elseif ($type === 'tRNS') {
                if ($hasColorKey || $hasData || ($colorType === 3 && !$hasPalette) || $colorType === 4 || $colorType === 6) {
                    throw new ImageProcessingException('Invalid or duplicate PNG transparency chunk.');
                }
                $hasColorKey = true;
            } elseif ($type === 'IEND') {
                if ($length !== 0 || !$hasData) {
                    throw new ImageProcessingException('Invalid PNG end chunk.');
                }
                if ($preserveBitDepth && $bitDepth > 8) {
                    throw new ImageProcessingException('GD cannot preserve the bit depth of this PNG.');
                }
                if ($hasColorKey && $bitDepth === 16) {
                    // GD strips the low bytes before resolving the color key.
                    // Distinct opaque samples can become transparent.
                    throw new ImageProcessingException('GD cannot preserve 16-bit PNG color-key transparency.');
                }

                // As with JPEG and WebP, bytes outside the image envelope do not
                // participate in re-encoding. CRCs and pixels remain libpng's job.
                return $colorType === 2 && !$hasColorKey;
            }
            $offset += $length + 12;
        }

        throw new ImageProcessingException('PNG image is missing its complete end chunk.');
    }
}
