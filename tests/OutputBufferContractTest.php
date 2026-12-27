<?php

declare(strict_types=1);

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageProcessingLimits;
use Componenta\Image\Gd\Internal\EncodedOutput;

test('bounded output capture is exact across multiple chunks and retains caller ownership', function (): void {
    $payload = str_repeat('abc', 50000);
    ob_start();
    try {
        echo 'caller';
        $level = ob_get_level();
        $encode = static function () use ($payload): bool {
            echo substr($payload, 0, 70000);
            echo substr($payload, 70000);
            return true;
        };
        expect(EncodedOutput::capture($encode, strlen($payload)))->toBe($payload);
        expect(fn() => EncodedOutput::capture($encode, strlen($payload) - 1))
            ->toThrow(ImageProcessingException::class, 'output byte limit');
        expect(ob_get_level())->toBe($level);
        expect(ob_get_contents())->toBe('caller');
    } finally {
        ob_end_clean();
    }
});

test('encoder failure and thrown exceptions cannot leak output to the caller', function (string $failure): void {
    ob_start();
    try {
        echo 'caller';
        $level = ob_get_level();
        $cause = new RuntimeException('encoder failure');
        try {
            EncodedOutput::capture(static function () use ($failure, $cause): bool {
                echo str_repeat('x', 70000);
                if ($failure === 'throws') {
                    throw $cause;
                }
                return false;
            }, 100000);
            throw new LogicException('Encoder failure was not detected.');
        } catch (RuntimeException $error) {
            if ($failure === 'throws') {
                expect($error)->toBe($cause);
            } else {
                expect($error)->toBeInstanceOf(ImageProcessingException::class);
            }
        }
        expect(ob_get_level())->toBe($level);
        expect(ob_get_contents())->toBe('caller');
    } finally {
        ob_end_clean();
    }
})->with(['returns false', 'throws']);

test('capture cleans unbalanced encoder buffers and preserves the caller buffer', function (bool $throws): void {
    $initialLevel = ob_get_level();
    $cause = new RuntimeException('fixture encoder failure');
    $failure = null;
    ob_start();
    try {
        echo 'caller';
        try {
            EncodedOutput::capture(static function () use ($throws, $cause): bool {
                ob_start();
                ob_start();
                echo 'partial encoder output';
                if ($throws) {
                    throw $cause;
                }
                return true;
            });
        } catch (RuntimeException $error) {
            $failure = $error;
        }
        $finalLevel = ob_get_level();
        $callerOutput = ob_get_contents();
    } finally {
        while (ob_get_level() > $initialLevel) {
            ob_end_clean();
        }
    }

    expect($finalLevel)->toBe($initialLevel + 1)
        ->and($callerOutput)->toBe('caller');
    if ($throws) {
        expect($failure)->toBe($cause);
    } else {
        expect($failure)->toBeInstanceOf(ImageProcessingException::class)
            ->and($failure?->getMessage())->toBe('Unexpected image output buffer state.');
    }
})->with(['returns with nested buffers' => false, 'throws with nested buffers' => true]);

test('capture retains the encoder exception when a nested output handler also fails', function (): void {
    $failure = new RuntimeException('encoder failure');
    $initialLevel = ob_get_level();
    ob_start();
    try {
        echo 'caller';
        try {
            EncodedOutput::capture(static function () use ($failure): bool {
                ob_start(static function (): never {
                    throw new RuntimeException('nested handler failure');
                });
                echo 'partial image';
                throw $failure;
            });
            throw new LogicException('Expected an encoder exception.');
        } catch (RuntimeException $error) {
            expect($error)->toBe($failure);
        }
        expect(ob_get_level())->toBe($initialLevel + 1)
            ->and(ob_get_contents())->toBe('caller');
    } finally {
        while (ob_get_level() > $initialLevel) {
            ob_end_clean();
        }
    }
});

test('native helpers translate a false result and reject an empty canvas', function (): void {
    expect(fn () => \Componenta\Image\Gd\Internal\NativeOperation::requireSuccess(static fn (): bool => false, 'Native encoder failed.'))
        ->toThrow(ImageProcessingException::class, 'Native encoder failed.');
    expect(fn () => \Componenta\Image\Gd\Internal\GdImagePreparer::transparentCanvas(1, 0))
        ->toThrow(ImageProcessingException::class, 'Invalid transparent canvas dimensions.');
});

test('public processor enforces the exact encoded byte limit independently for every encoder', function (string $target): void {
    if (!(new GdProcessor())->supports('image/png', $target)) {
        $this->markTestSkipped('Native codec unavailable.');
    }
    $image = imagecreatetruecolor(24, 16);
    imagefilledrectangle($image, 0, 0, 11, 15, imagecolorallocate($image, 220, 40, 30));
    $raw = EncodedOutput::capture(static fn(): bool => imagepng($image));
    $options = new ImageProcessingOptions(new GdEncodingOptions($target, quality: $target === 'image/png' ? null : 82, compressionLevel: $target === 'image/png' ? 6 : null), ['image/png']);
    $result = (new GdProcessor())->process($raw, $options);
    expect((new GdProcessor())->process($raw, $options, new ImageProcessingLimits(maxOutputBytes: strlen($result))))->toBe($result);
    expect(fn() => (new GdProcessor())->process($raw, $options, new ImageProcessingLimits(maxOutputBytes: strlen($result) - 1)))
        ->toThrow(ImageProcessingException::class, 'output byte limit');
})->with(['image/png', 'image/jpeg', 'image/webp', 'image/avif']);
