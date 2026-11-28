<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

/** @internal */
final class JpegOrientation
{
    private function __construct() {}

    /** @throws ImageProcessingException */
    public static function read(string $raw): int
    {
        // Only an APP1 marker in the JPEG header can declare EXIF orientation.
        $tiff = self::exifPayload($raw);
        if ($tiff === null) {
            return 1;
        }

        self::assertOrientationTag($tiff);

        // The APP1 TIFF payload is at most 65,527 bytes. Parse only that block,
        // without unrelated XMP APP1 segments or the JPEG image data.
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            throw new ImageProcessingException('Unable to open JPEG metadata stream.');
        }
        try {
            if (fwrite($stream, $tiff) !== strlen($tiff) || !rewind($stream)) {
                throw new ImageProcessingException('Unable to prepare JPEG metadata stream.');
            }
            $metadata = exif_read_data($stream, 'IFD0', true, false);
            $orientation = $metadata === false ? 1 : ($metadata['IFD0']['Orientation'] ?? 1);
            if (!is_int($orientation) || $orientation < 1 || $orientation > 8) {
                throw new ImageProcessingException('Invalid JPEG orientation.');
            }

            return $orientation;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Native EXIF parsing collapses duplicate tags and may treat an empty
     * Orientation value as absent. Check only the IFD0 table and orientation
     * entry; the native reader still handles the remaining EXIF metadata.
     * @throws ImageProcessingException
     */
    private static function assertOrientationTag(string $tiff): void
    {
        $size = strlen($tiff);
        $order = substr($tiff, 0, 2);
        if ($size < 8 || ($order !== 'II' && $order !== 'MM')) {
            throw new ImageProcessingException('Invalid JPEG EXIF TIFF header.');
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        if (self::unsignedField($short, $tiff, 2) !== 42) {
            throw new ImageProcessingException('Invalid JPEG EXIF TIFF header.');
        }

        $offset = self::unsignedField($long, $tiff, 4);
        if ($offset < 8 || $offset > $size - 6) {
            throw new ImageProcessingException('Invalid JPEG EXIF IFD0 offset.');
        }
        $count = self::unsignedField($short, $tiff, $offset);
        $offset += 2;
        // Each directory entry occupies 12 bytes; the four-byte next-IFD
        // pointer must also fit. No allocation depends on a declared count.
        if ($count > intdiv($size - $offset - 4, 12)) {
            throw new ImageProcessingException('Truncated JPEG EXIF IFD0 directory.');
        }

        $hasOrientation = false;
        for ($index = 0; $index < $count; ++$index, $offset += 12) {
            if (self::unsignedField($short, $tiff, $offset) !== 0x0112) {
                continue;
            }
            if ($hasOrientation) {
                throw new ImageProcessingException('Duplicate JPEG EXIF orientation tag.');
            }
            $hasOrientation = true;
            if (self::unsignedField($short, $tiff, $offset + 2) !== 3
                || self::unsignedField($long, $tiff, $offset + 4) !== 1) {
                throw new ImageProcessingException('Invalid JPEG EXIF orientation tag type or count.');
            }
            $value = self::unsignedField($short, $tiff, $offset + 8);
            if ($value < 1 || $value > 8) {
                throw new ImageProcessingException('Invalid JPEG orientation.');
            }
        }
    }

    /** @throws ImageProcessingException */
    private static function unsignedField(string $format, string $tiff, int $offset): int
    {
        $value = unpack($format . 'value', $tiff, $offset)['value'] ?? null;
        if (!is_int($value) || $value < 0) {
            throw new ImageProcessingException('Unsupported JPEG EXIF integer field.');
        }
        return $value;
    }

    private static function exifPayload(string $raw): ?string
    {
        $size = strlen($raw);
        // Skip SOI, then walk segment lengths without inspecting compressed pixels.
        $offset = 2;
        $tiff = null;
        while ($offset < $size && $raw[$offset] === "\xff") {
            do {
                ++$offset;
            } while ($offset < $size && $raw[$offset] === "\xff");
            if ($offset >= $size) {
                break;
            }
            $marker = ord($raw[$offset++]);
            if ($marker === 0xda || $marker === 0xd9) {
                break;
            }
            if ($marker === 0x01 || ($marker >= 0xd0 && $marker <= 0xd7)) {
                continue;
            }
            if ($size - $offset < 2) {
                break;
            }
            $length = ord($raw[$offset]) * 256 + ord($raw[$offset + 1]);
            if ($length < 2 || $length > $size - $offset) {
                break;
            }
            if ($marker === 0xe1 && $length >= 8 && substr($raw, $offset + 2, 6) === "Exif\0\0") {
                // APP1 also carries unrelated formats (e.g. XMP). Only a second
                // actual Exif attribute segment makes orientation ambiguous.
                if ($tiff !== null) {
                    throw new ImageProcessingException('Duplicate JPEG EXIF attribute segment.');
                }
                $tiff = substr($raw, $offset + 8, $length - 8);
            }
            $offset += $length;
        }

        return $tiff;
    }
}
