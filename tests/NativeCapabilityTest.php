<?php

declare(strict_types=1);

use Componenta\Image\Gd\Internal\EncodedOutput;

function disabledNativeFixture(string $source): string
{
    $image = imagecreatetruecolor(12, 8);
    return EncodedOutput::capture(static fn(): bool => match ($source) {
        'image/jpeg' => imagejpeg($image, null, 90),
        'image/png' => imagepng($image),
    });
}

test('native capability checks reject unavailable processing operations in an isolated PHP process', function (string $disabled, string $source, string $target, bool $supported): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Process creation is unavailable.');
    }
    $process = proc_open([
        PHP_BINARY, '-d', 'disable_functions=' . $disabled,
        __DIR__ . '/fixtures/disabled-native.php', $source, $target, base64_encode(disabledNativeFixture($source)),
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect($stderr)->toBe('');
    expect(proc_close($process))->toBe(0);
    expect(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))
        ->toBe([$supported, $supported ? 'success' : 'processing-error']);
})->with([
    ['getimagesizefromstring', 'image/png', 'image/png', false],
    ['imagesx', 'image/png', 'image/png', false],
    ['imagepng', 'image/png', 'image/png', false],
    ['imagecreatefromstring', 'image/png', 'image/png', false],
    ['ob_start', 'image/png', 'image/png', false],
    ['imageflip', 'image/jpeg', 'image/jpeg', false],
    ['exif_read_data', 'image/jpeg', 'image/jpeg', false],
    ['imagesavealpha', 'image/png', 'image/png', false],
    ['imagecolorset', 'image/png', 'image/png', false],
    ['imagepalettetotruecolor', 'image/png', 'image/webp', false],
    ['imagecolorallocate', 'image/png', 'image/jpeg', false],
    ['exif_read_data', 'image/png', 'image/png', true],
    ['imagecolorallocate', 'image/jpeg', 'image/jpeg', true],
]);


test('disabled resampling does not prohibit crop or identity geometry', function (string $mode, string $outcome): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Process creation is unavailable.');
    }
    $image = imagecreatetruecolor(12, 8);
    $raw = EncodedOutput::capture(static fn(): bool => imagepng($image));
    $process = proc_open([
        PHP_BINARY, '-d', 'disable_functions=imagecopyresampled',
        __DIR__ . '/fixtures/disabled-native.php',
        'image/png', 'image/png', base64_encode($raw), $mode,
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect($stderr)->toBe('');
    expect(proc_close($process))->toBe(0);
    expect(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->toBe([true, $outcome]);
})->with([['crop', 'success'], ['identity', 'success'], ['resize', 'processing-error']]);

test('missing native pixel copying fails an explicit crop without invalidating the codec pair', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Process creation is unavailable.');
    }
    $raw = disabledNativeFixture('image/png');
    $process = proc_open([
        PHP_BINARY, '-d', 'disable_functions=imagecopy', __DIR__ . '/fixtures/disabled-native.php',
        'image/png', 'image/png', base64_encode($raw), 'crop',
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect($stderr)->toBe('')
        ->and(proc_close($process))->toBe(0)
        ->and(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->toBe([true, 'processing-error']);
});

test('native GD error results are classified through the processor API', function (): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Process creation is unavailable.');
    }
    $process = proc_open([PHP_BINARY, __DIR__ . '/fixtures/native-gd-failures.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, $stderr . $stdout)
        ->and($stderr)->toBe('')
        ->and($stdout)->toBe("GD failures classified.\n");
});
