<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

use function str_starts_with;
use function strpos;
use function substr;

/** @internal */
final class JpegStructure
{
    private function __construct() {}

    /**
     * Verify that the outer JPEG stream reaches EOI after a scan. Segment
     * payloads (including EXIF thumbnails) may contain arbitrary marker bytes.
     * Extract the sole EXIF TIFF payload before the first scan in the same pass.
     * This is a structural check, not a full entropy/metadata validator.
     * @throws ImageProcessingException
     */
    public static function inspect(string $raw): ?string
    {
        $size = strlen($raw);
        if (!str_starts_with($raw, "\xff\xd8")) {
            throw new ImageProcessingException('Missing JPEG start marker.');
        }

        $offset = 2;
        $inScan = false;
        $hasScan = false;
        $tiff = null;
        $duplicateExif = false;
        while ($offset < $size) {
            if ($inScan) {
                // Skip compressed bytes in native code rather than walking pixels.
                $markerOffset = strpos($raw, "\xff", $offset);
                if ($markerOffset === false) {
                    break;
                }
                $offset = $markerOffset;
            } elseif ($raw[$offset] !== "\xff") {
                throw new ImageProcessingException('Invalid JPEG marker boundary.');
            }

            $offset += strspn($raw, "\xff", $offset);
            if ($offset >= $size) {
                break;
            }
            $marker = ord($raw[$offset++]);
            if ($inScan && ($marker === 0 || ($marker >= 0xd0 && $marker <= 0xd7))) {
                // FF00 is a stuffed data byte; RST markers continue the scan.
                continue;
            }
            if ($marker === 0xd9) {
                if ($hasScan) {
                    if ($duplicateExif) {
                        throw new ImageProcessingException('Duplicate JPEG EXIF attribute segment.');
                    }
                    return $tiff;
                }
                throw new ImageProcessingException('JPEG end marker precedes image data.');
            }
            if ($marker === 0x01) {
                // Standalone TEM marker.
                continue;
            }
            if ($marker === 0 || $marker === 0xd8 || ($marker >= 0xd0 && $marker <= 0xd7)
                || $size - $offset < 2) {
                throw new ImageProcessingException('Invalid or incomplete JPEG marker.');
            }

            $length = ord($raw[$offset]) * 256 + ord($raw[$offset + 1]);
            if ($length < 2 || $length > $size - $offset) {
                throw new ImageProcessingException('Invalid JPEG segment length.');
            }
            if (!$hasScan && $marker === 0xe1 && $length >= 8
                && substr($raw, $offset + 2, 6) === "Exif\0\0") {
                // Only a real EXIF APP1 before the first scan defines IFD0.
                // Preserve framing-error precedence and bound the retained TIFF.
                if ($tiff === null) {
                    $tiff = substr($raw, $offset + 8, $length - 8);
                } else {
                    $duplicateExif = true;
                }
            }
            $offset += $length;

            // SOS starts a scan; DNL can occur within one without terminating it.
            $inScan = $marker === 0xda || ($inScan && $marker === 0xdc);
            if ($marker === 0xda) {
                $hasScan = true;
            }
        }

        throw new ImageProcessingException('JPEG image is missing its end marker.');
    }
}
