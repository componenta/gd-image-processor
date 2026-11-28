<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

/**
 * Validate RLE4/RLE8 command boundaries before GD can clip runs or accept
 * a stream without an end-of-bitmap command. Pixel decoding remains native.
 * @internal
 */
final class BmpRleStructure
{
    private function __construct() {}

    /** @return bool Whether the RLE stream leaves pixels at their default palette index. @throws ImageProcessingException */
    public static function assertComplete(string $raw, int $width, int $height): bool
    {
        // OS/2 CORE has no compression field. Other unsupported DIB headers
        // are left to the native decoder.
        if (strlen($raw) < 38) {
            return false;
        }
        $headerSize = unpack('Vsize', $raw, 14)['size'] ?? null;
        if (!is_int($headerSize) || !in_array($headerSize, [40, 64, 108, 124], true)) {
            return false;
        }
        $compression = unpack('Vcompression', $raw, 30)['compression'] ?? null;
        if ($compression !== 1 && $compression !== 2) {
            return false;
        }
        $depth = unpack('vdepth', $raw, 28)['depth'] ?? null;
        $offset = unpack('Voffset', $raw, 10)['offset'] ?? null;
        $dataSize = unpack('Vsize', $raw, 34)['size'] ?? null;
        $fileSize = unpack('Vsize', $raw, 2)['size'] ?? null;
        $size = strlen($raw);
        if (!is_int($offset) || !is_int($dataSize) || !is_int($fileSize)
            || $depth !== ($compression === 1 ? 8 : 4)
            || $offset < 14 + $headerSize || $offset > $size) {
            throw new ImageProcessingException('Invalid BMP RLE header.');
        }

        // The palette precedes the pixel offset. GD otherwise seeks back into
        // the header/palette and can interpret those bytes as RLE commands.
        $colors = unpack('Vcolors', $raw, 46)['colors'] ?? null;
        if (!is_int($colors) || $colors > (1 << $depth)) {
            throw new ImageProcessingException('Invalid BMP RLE palette.');
        }
        $colorCount = $colors === 0 ? 1 << $depth : $colors;
        $paletteSize = $colorCount * 4;
        if ($offset - 14 - $headerSize < $paletteSize) {
            throw new ImageProcessingException('Invalid BMP RLE palette or pixel offset.');
        }

        // A zero legacy size field is treated as unspecified. A nonzero
        // declared envelope must actually contain the commands.
        if ($fileSize !== 0 && ($fileSize > $size || $fileSize < $offset)) {
            throw new ImageProcessingException('Invalid BMP RLE file size.');
        }
        $end = $fileSize === 0 ? $size : $fileSize;
        if ($dataSize > $end - $offset) {
            throw new ImageProcessingException('Truncated BMP RLE data.');
        }
        if ($dataSize !== 0) {
            $end = $offset + $dataSize;
        }

        $x = 0;
        $y = 0;
        $sparse = false;
        $paletteMask = null;
        while ($end - $offset >= 2) {
            $count = ord($raw[$offset++]);
            $command = ord($raw[$offset++]);
            if ($count === 0 && $command === 1) {
                // EOB can terminate a sparse image before the final row.
                return $sparse || ($y < $height && ($y < $height - 1 || $x < $width));
            }
            if ($y >= $height) {
                throw new ImageProcessingException('BMP RLE data extends beyond the image.');
            }
            if ($count === 0 && $command === 0) {
                $sparse = $sparse || $x < $width;
                $x = 0;
                ++$y;
                continue;
            }
            if ($count === 0 && $command === 2) {
                if ($end - $offset < 2) {
                    throw new ImageProcessingException('Truncated BMP RLE delta.');
                }
                $dx = ord($raw[$offset++]);
                $dy = ord($raw[$offset++]);
                $sparse = $sparse || $dx !== 0 || $dy !== 0;
                $x += $dx;
                $y += $dy;
                if ($x > $width || $y >= $height) {
                    throw new ImageProcessingException('BMP RLE delta exceeds image dimensions.');
                }
                continue;
            }

            $pixels = $count === 0 ? $command : $count;
            if ($pixels > $width - $x) {
                throw new ImageProcessingException('BMP RLE run exceeds image width.');
            }
            $x += $pixels;
            if ($count === 0) {
                $bytes = $depth === 8 ? $pixels : intdiv($pixels + 1, 2);
                $packetSize = $bytes + ($bytes & 1); // word-aligned literal packet
                if ($packetSize > $end - $offset) {
                    throw new ImageProcessingException('Truncated BMP RLE literal run.');
                }
                if ($colorCount < (1 << $depth)) {
                    $paletteMask ??= self::literalPaletteMask($depth, $colorCount);
                    [$mask, $exclude] = $paletteMask;
                    // RLE4's final low nibble and word padding are not pixels.
                    $wholeBytes = $depth === 8 ? $pixels : intdiv($pixels, 2);
                    $matched = $exclude
                        ? strcspn($raw, $mask, $offset, $wholeBytes)
                        : strspn($raw, $mask, $offset, $wholeBytes);
                    if ($matched !== $wholeBytes
                        || ($depth === 4 && ($pixels & 1) !== 0 && (ord($raw[$offset + $wholeBytes]) >> 4) >= $colorCount)) {
                        throw new ImageProcessingException('BMP RLE pixel refers to an unavailable palette entry.');
                    }
                }
                $offset += $packetSize;
            } elseif (($depth === 8 && $command >= $colorCount)
                || ($depth === 4 && (($command >> 4) >= $colorCount || ($count > 1 && ($command & 15) >= $colorCount)))) {
                throw new ImageProcessingException('BMP RLE pixel refers to an unavailable palette entry.');
            }
        }
        throw new ImageProcessingException('BMP RLE image is missing its end marker.');
    }

    /** @return array{string, bool} The shorter binary character set and whether to exclude it. */
    private static function literalPaletteMask(int $depth, int $colorCount): array
    {
        $allowed = '';
        $excluded = '';
        for ($value = 0; $value < 256; ++$value) {
            $valid = $depth === 8 ? $value < $colorCount
                : ($value >> 4) < $colorCount && ($value & 15) < $colorCount;
            if ($valid) {
                $allowed .= chr($value);
            } else {
                $excluded .= chr($value);
            }
        }
        return strlen($allowed) <= strlen($excluded) ? [$allowed, false] : [$excluded, true];
    }
}
