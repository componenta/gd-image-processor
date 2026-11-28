<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

use Componenta\Image\Processing\Exception\ImageProcessingException;

/** Synchronous native calls with scoped warning translation. @internal */
final class NativeOperation
{
    private function __construct() {}

    /**
     * @param callable(): bool $operation
     * @throws ImageProcessingException
     */
    public static function requireSuccess(callable $operation, string $message): void
    {
        // PHP 8.5 narrows several GD return types to true; PHP 8.4 also needs false handling.
        if (!self::run($operation)) {
            throw new ImageProcessingException($message);
        }
    }

    /**
     * Native calls are synchronous and execute no user callbacks.
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws ImageProcessingException If GD reports a warning or an error.
     */
    public static function run(callable $operation): mixed
    {
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        }, E_WARNING | E_NOTICE);
        try {
            return $operation();
        } catch (\ErrorException|\ValueError $error) {
            throw new ImageProcessingException('GD image operation failed.', previous: $error);
        } finally {
            restore_error_handler();
        }
    }
}
