<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

use function in_array;
use function substr;

/**
 * Check supported BMP headers, palette and raster bounds before native decoding.
 * The RLE walk checks commands, not reconstructed pixels.
 * @internal
 */
final class BmpStructure
{
    private const array HEADER_SIZES = [12, 40, 64, 108, 124];

    private function __construct() {}

    /**
     * @return array{bool, ?int} Sparse RLE flag and corrected raster size for GD files that omit row padding.
     * @throws ImageProcessingException
     */
    public static function assertComplete(string $raw, int $width, int $height): array
    {
        [$headerSize, $core, $depth, $compression, $rle, $offset, $end] = self::readHeader($raw);
        $headerEnd = 14 + $headerSize;

        $colorCount = 0;
        if ($depth <= 8) {
            $colors = $core ? 0 : self::uint32($raw, 46);
            if ($colors > (1 << $depth)) {
                throw new ImageProcessingException('Invalid BMP palette.');
            }
            $colorCount = $colors === 0 ? 1 << $depth : $colors;
            if ($offset - $headerEnd < $colorCount * ($core ? 3 : 4)) {
                throw new ImageProcessingException('Invalid BMP palette or pixel offset.');
            }
        }

        if ($rle) {
            $dataSize = self::uint32($raw, 34);
            if ($dataSize > $end - $offset) {
                throw new ImageProcessingException('Truncated BMP RLE data.');
            }
            if ($dataSize !== 0) {
                $end = $offset + $dataSize;
            }
            return [self::assertRle($raw, $width, $height, $depth, $offset, $end, $colorCount), null];
        }

        if ($compression === 0) {
            return [false, self::assertUncompressed($raw, $width, $height, $depth, $offset, $end, $colorCount, $headerSize)];
        }
        // Other compression schemes remain subject to native codec support.
        return [false, null];
    }

    /** Preserve codec-specific diagnostics when a complete supported header is available. */
    public static function diagnoseRejectedHeader(string $raw): void
    {
        $size = strlen($raw);
        if ($size < 26) {
            return;
        }
        $headerSize = unpack('Vsize', $raw, 14)['size'] ?? null;
        if (is_int($headerSize) && in_array($headerSize, self::HEADER_SIZES, true) && $size >= 14 + $headerSize) {
            self::readHeader($raw);
        }
    }

    /** @return array{int, bool, int, int, bool, int, int} */
    private static function readHeader(string $raw): array
    {
        $size = strlen($raw);
        if ($size < 26) {
            throw new ImageProcessingException('Truncated BMP header.');
        }
        $headerSize = self::uint32($raw, 14);
        if (!in_array($headerSize, self::HEADER_SIZES, true)) {
            // Other DIB variants are not decoded by the supported GD builds.
            throw new ImageProcessingException('Unsupported BMP header.');
        }
        $headerEnd = 14 + $headerSize;
        if ($size < $headerEnd) {
            throw new ImageProcessingException('Truncated BMP header.');
        }

        $core = $headerSize === 12;
        $planes = unpack('vplanes', $raw, $core ? 22 : 26)['planes'] ?? null;
        $depth = unpack('vdepth', $raw, $core ? 24 : 28)['depth'] ?? null;
        if ($planes !== 1 || !is_int($depth) || !in_array($depth, [1, 4, 8, 16, 24, 32], true)) {
            throw new ImageProcessingException('Invalid BMP planes or bit depth.');
        }
        $compression = $core ? 0 : self::uint32($raw, 30);
        $rle = $compression === 1 || $compression === 2;
        // The last byte contains the sign of the little-endian BMP height on both platforms.
        if ($rle && ($depth !== ($compression === 1 ? 8 : 4)
            || (ord($raw[25]) & 0x80) !== 0)) {
            throw new ImageProcessingException('Invalid BMP RLE header.');
        }

        if ($depth <= 8 && ($headerSize === 108 || $headerSize === 124) && !$rle && $compression !== 0) {
            throw new ImageProcessingException('Unsupported indexed BMP compression.');
        }

        $offset = self::uint32($raw, 10);
        $fileSize = self::uint32($raw, 2);
        if ($offset < $headerEnd || $offset > $size) {
            throw new ImageProcessingException('Invalid BMP pixel offset.');
        }
        if ($fileSize !== 0 && ($fileSize > $size || $fileSize < $offset)) {
            throw new ImageProcessingException($rle ? 'Invalid BMP RLE file size.' : 'Invalid BMP file size.');
        }
        $end = $fileSize === 0 ? $size : $fileSize;
        return [$headerSize, $core, $depth, $compression, $rle, $offset, $end];
    }

    /**
     * Prepare a native-compatible view of an already validated BMP.
     * GD 2.3.x reads indexed V4/V5 palettes at the end of the first 40
     * DIB bytes. Remove only the additional DIB metadata, which GD does not
     * preserve anyway. Palette, gap, raster and trailing data remain intact.
     */
    public static function prepareForDecode(string $raw, ?int $correctedRasterSize = null): string
    {
        if ($correctedRasterSize !== null) {
            // Some GD decoders enforce both lengths. Keep trailing data outside
            // the declared raster and copy the large suffix only once.
            $end = self::uint32($raw, 10) + $correctedRasterSize;
            $header = pack('V', $end) . substr($raw, 6, 28) . pack('V', $correctedRasterSize);
            return substr_replace($raw, $header, 2, 36);
        }

        $headerSize = self::uint32($raw, 14);
        if ($headerSize !== 108 && $headerSize !== 124) {
            return $raw;
        }
        $depth = unpack('vdepth', $raw, 28)['depth'] ?? null;
        if (!is_int($depth) || $depth > 8 || !in_array(self::uint32($raw, 30), [0, 1, 2], true)) {
            return $raw;
        }

        $removed = $headerSize - 40;
        $fileSize = self::uint32($raw, 2);
        $pixelOffset = self::uint32($raw, 10);
        $header = substr($raw, 0, 2)
            . pack('V', $fileSize === 0 ? 0 : $fileSize - $removed)
            . substr($raw, 6, 4)
            . pack('V2', $pixelOffset - $removed, 40)
            . substr($raw, 18, 36);
        // Replace the small prefix directly; do not allocate a separate copy
        // of the potentially multi-megabyte palette and raster suffix.
        return substr_replace($raw, $header, 0, 14 + $headerSize);
    }

    /** @throws ImageProcessingException */
    private static function assertUncompressed(string $raw, int $width, int $height, int $depth, int $offset, int $end, int $colorCount, int $headerSize): ?int
    {
        if ($width < 1 || $height < 1 || $width > intdiv(PHP_INT_MAX - 31, $depth)) {
            throw new ImageProcessingException('Invalid BMP raster dimensions.');
        }
        $correctedRasterSize = null;
        $stride = intdiv($width * $depth + 31, 32) * 4;
        if ($height > intdiv($end - $offset, $stride)) {
            // GD's BMP encoder writes all row padding, but for uncompressed
            // 8/24-bit Windows V3 output it omits that padding from both size
            // fields. Accept only that exact discrepancy and only when the
            // entire padded raster is physically present.
            $packedStride = intdiv($width * $depth + 7, 8);
            if ($headerSize !== 40 || ($depth !== 8 && $depth !== 24) || $packedStride === $stride
                || $height > intdiv(strlen($raw) - $offset, $stride)
                || $end - $offset !== $packedStride * $height
                || self::uint32($raw, 34) !== $packedStride * $height) {
                throw new ImageProcessingException('Truncated BMP pixel data.');
            }
            $correctedRasterSize = $stride * $height;
            if ($correctedRasterSize > 0xffffffff - $offset) {
                throw new ImageProcessingException('Invalid BMP file size.');
            }
        }
        if ($depth <= 8 && $colorCount < (1 << $depth)) {
            $mask = self::literalPaletteMask($depth, $colorCount);
            for ($row = 0; $row < $height; ++$row, $offset += $stride) {
                self::assertPalettePixels($raw, $offset, $width, $depth, $colorCount, $mask, 'BMP');
            }
        }
        return $correctedRasterSize;
    }

    /** @throws ImageProcessingException */
    private static function assertRle(string $raw, int $width, int $height, int $depth, int $offset, int $end, int $colorCount): bool
    {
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
                    self::assertPalettePixels($raw, $offset, $pixels, $depth, $colorCount, $paletteMask, 'BMP RLE');
                }
                $offset += $packetSize;
            } elseif (($depth === 8 && $command >= $colorCount)
                || ($depth === 4 && (($command >> 4) >= $colorCount || ($count > 1 && ($command & 15) >= $colorCount)))) {
                throw new ImageProcessingException('BMP RLE pixel refers to an unavailable palette entry.');
            }
        }
        throw new ImageProcessingException('BMP RLE image is missing its end marker.');
    }

    /** @throws ImageProcessingException */
    private static function uint32(string $raw, int $offset): int
    {
        $value = unpack('Vvalue', $raw, $offset)['value'] ?? null;
        if (!is_int($value) || $value < 0) {
            throw new ImageProcessingException('Invalid BMP integer field.');
        }
        return $value;
    }

    /** @param array{string, bool} $paletteMask @throws ImageProcessingException */
    private static function assertPalettePixels(string $raw, int $offset, int $pixels, int $depth, int $colorCount, array $paletteMask, string $format): void
    {
        [$mask, $exclude] = $paletteMask;
        $pixelsPerByte = intdiv(8, $depth);
        $wholeBytes = intdiv($pixels, $pixelsPerByte);
        $matched = $exclude ? strcspn($raw, $mask, $offset, $wholeBytes)
            : strspn($raw, $mask, $offset, $wholeBytes);
        if ($matched !== $wholeBytes) {
            throw new ImageProcessingException($format . ' pixel refers to an unavailable palette entry.');
        }
        // Unused low bits and alignment padding are not pixel indices.
        $remaining = $pixels % $pixelsPerByte;
        if ($remaining !== 0) {
            $last = ord($raw[$offset + $wholeBytes]);
            for ($index = 0; $index < $remaining; ++$index) {
                if ((($last >> (8 - ($index + 1) * $depth)) & ((1 << $depth) - 1)) >= $colorCount) {
                    throw new ImageProcessingException($format . ' pixel refers to an unavailable palette entry.');
                }
            }
        }
    }

    /** @return array{string, bool} The shorter binary character set and whether to exclude it. */
    private static function literalPaletteMask(int $depth, int $colorCount): array
    {
        $allowed = '';
        $excluded = '';
        for ($value = 0; $value < 256; ++$value) {
            $valid = match ($depth) {
                8 => $value < $colorCount,
                4 => ($value >> 4) < $colorCount && ($value & 15) < $colorCount,
                1 => $value === 0, // a short one-bit palette has only index zero
                default => throw new \LogicException('Unexpected indexed BMP bit depth.'),
            };
            if ($valid) {
                $allowed .= chr($value);
            } else {
                $excluded .= chr($value);
            }
        }
        return strlen($allowed) <= strlen($excluded) ? [$allowed, false] : [$excluded, true];
    }
}
