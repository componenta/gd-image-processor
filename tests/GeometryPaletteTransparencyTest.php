<?php

declare(strict_types=1);

use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\ImageCrop;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageResize;

// Fixtures contain independent PNG sample values, not pixels produced by GD.
// Nonzero grayscale keys and repeated RGB entries with distinct alpha are
// especially important when GD converts palette indices to truecolor.
dataset('geometry palette transparency fixtures', [
    'grayscale 1-bit' => ['iVBORw0KGgoAAAANSUhEUgAAABgAAAAIAQAAAADL2gLOAAAAAnRSTlMAAQGU/a4AAAAPSURBVHicY/jPwMCABwMAh5gH+SM46EoAAAAASUVORK5CYII=', [[127, 255, 255, 255], [0, 0, 0, 0], [0, 0, 0, 0]]],
    'grayscale 2-bit' => ['iVBORw0KGgoAAAANSUhEUgAAABgAAAAIAgAAAACMengeAAAAAnRSTlMAAQGU/a4AAAASSURBVHicYwgNZWD4/5+BVAoAPhYVQWjrKEcAAAAASUVORK5CYII=', [[127, 85, 85, 85], [0, 0, 0, 0], [0, 255, 255, 255]]],
    'grayscale 4-bit' => ['iVBORw0KGgoAAAANSUhEUgAAABgAAAAIBAAAAAADOo2+AAAAAnRSTlMAB+j3WJsAAAAUSURBVHicYygHAgYg+A8EDLTjAAA77y7BfyXa6gAAAABJRU5ErkJggg==', [[127, 119, 119, 119], [0, 0, 0, 0], [0, 255, 255, 255]]],
    'grayscale 8-bit' => ['iVBORw0KGgoAAAANSUhEUgAAABgAAAAICAAAAADGymC/AAAAAnRSTlMAf7YpoZUAAAAUSURBVHicY6iHAgYo+A8FDENLAgBQ5F+BQD3zMAAAAABJRU5ErkJggg==', [[127, 127, 127, 127], [0, 0, 0, 0], [0, 255, 255, 255]]],
    'duplicate RGB with different alpha' => ['iVBORw0KGgoAAAANSUhEUgAAACAAAAAIAgMAAADl6xU8AAAADFBMVEUoUIwoUIwUZMjmHiiHfZEeAAAABHRSTlMA/38Apaw3TgAAABRJREFUeJxjYGAIDV216v9/BsoYAEbkH+FFSHNPAAAAAElFTkSuQmCC', [[127, 40, 80, 140], [0, 40, 80, 140], [64, 20, 100, 200], [127, 230, 30, 40]]],
    'short alpha table' => ['iVBORw0KGgoAAAANSUhEUgAAACAAAAAIAgMAAADl6xU8AAAADFBMVEUoUIwoUIwUZMjmHiiHfZEeAAAAA3RSTlP/AH+EVJyeAAAAFElEQVR4nGNgYAgNXbXq/38GyhgARuQf4UVIc08AAAAASUVORK5CYII=', [[0, 40, 80, 140], [127, 40, 80, 140], [64, 20, 100, 200], [0, 230, 30, 40]]],
]);

test('geometry preserves grayscale and indexed transparency independently of PNG representation', function (string $fixture, array $expected, string $operation, string $target): void {
    $processor = new GdProcessor();
    if (!$processor->supports('image/png', $target) || ($target === 'image/webp' && !defined('IMG_WEBP_LOSSLESS'))) {
        $this->markTestSkipped('Native encoder unavailable.');
    }

    $source = base64_decode($fixture, true);
    expect($source)->toBeString();
    $width = count($expected) * 8;
    $patch = $operation === 'resize' ? 4 : 8;
    $geometry = match ($operation) {
        'crop' => new ImageGeometryOptions(crop: new ImageCrop(0, 1, $width, 6)),
        'resize' => new ImageGeometryOptions(resize: ImageResize::exact(intdiv($width, 2), 4)),
    };
    $encoding = $target === 'image/webp' ? new GdEncodingOptions($target, lossless: true) : $target;
    $output = $processor->process($source, new ImageProcessingOptions($encoding, ['image/png'], $geometry));
    $decoded = imagecreatefromstring($output);
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([$patch * count($expected), $operation === 'resize' ? 4 : 6]);
    foreach ($expected as $index => [$expectedAlpha, $red, $green, $blue]) {
        $pixel = imagecolorat($decoded, $index * $patch + intdiv($patch, 2), 2);
        $color = imagecolorsforindex($decoded, $pixel);
        expect($color['alpha'])->toBe($expectedAlpha);
        if ($expectedAlpha < 127) {
            expect([$color['red'], $color['green'], $color['blue']])->toBe([$red, $green, $blue]);
        }
    }
})->with('geometry palette transparency fixtures')->with(['crop', 'resize'])->with(['image/png', 'image/webp']);

test('direct PNG re-encoding preserves grayscale and indexed transparency without a geometry conversion', function (string $fixture, array $expected): void {
    $source = base64_decode($fixture, true);
    expect($source)->toBeString();
    $processor = new GdProcessor();
    $options = new ImageProcessingOptions('image/png', ['image/png']);
    $decoded = imagecreatefromstring($processor->process($source, $options));
    expect($decoded)->toBeInstanceOf(GdImage::class);
    expect([imagesx($decoded), imagesy($decoded)])->toBe([count($expected) * 8, 8]);

    foreach ($expected as $index => [$alpha, $red, $green, $blue]) {
        $color = imagecolorsforindex($decoded, imagecolorat($decoded, $index * 8 + 4, 4));
        expect($color['alpha'])->toBe($alpha);
        if ($alpha < 127) {
            expect([$color['red'], $color['green'], $color['blue']])->toBe([$red, $green, $blue]);
        }
    }
})->with('geometry palette transparency fixtures');
