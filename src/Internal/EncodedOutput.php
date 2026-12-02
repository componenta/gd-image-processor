<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Throwable;

/** @internal */
final class EncodedOutput
{
    private function __construct() {}

    /**
     * Encoder callback exceptions propagate unchanged.
     * @param callable(): bool $encode
     * @throws ImageProcessingException If buffering, encoding or the output limit fails.
     */
    public static function capture(callable $encode, int $maxBytes = PHP_INT_MAX): string
    {
        $content = '';
        $overflow = false;
        $level = ob_get_level();
        // GD writes to the PHP output layer. Consume chunks without forwarding any
        // bytes to the caller's buffer; retain at most maxBytes of encoded data.
        if (!ob_start(static function (string $chunk) use (&$content, &$overflow, $maxBytes): string {
            if (!$overflow) {
                if (strlen($chunk) > $maxBytes - strlen($content)) {
                    $overflow = true;
                    $content = '';
                } else {
                    $content .= $chunk;
                }
            }

            return '';
        }, 65536)) {
            throw new ImageProcessingException('Unable to open image output buffer.');
        }

        try {
            $success = $encode();
            if (ob_get_level() !== $level + 1) {
                throw new ImageProcessingException('Unexpected image output buffer state.');
            }
            if (!ob_end_flush()) {
                throw new ImageProcessingException('Unable to finalize image output buffer.');
            }
            if ($overflow) {
                throw new ImageProcessingException('Encoded image exceeds the output byte limit.');
            }
            if (!$success || $content === '') {
                throw new ImageProcessingException('Image encoding failed.');
            }

            return $content;
        } catch (Throwable $failure) {
            while (ob_get_level() > $level) {
                $currentLevel = ob_get_level();
                try {
                    @ob_end_clean();
                } catch (Throwable) { // @phpstan-ignore catch.neverThrown (PHP invokes the user output handler here.)
                    // Preserve the encoder failure if an output handler also fails.
                }
                if (ob_get_level() >= $currentLevel) {
                    break;
                }
            }
            throw $failure;
        }
    }
}
