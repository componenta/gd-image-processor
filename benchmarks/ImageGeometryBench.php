<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Benchmarks;

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageCrop;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageResize;
use Componenta\Image\Processing\RgbColor;
use PhpBench\Attributes as Bench;
use RuntimeException;

#[Bench\BeforeMethods('prepare')]
#[Bench\ParamProviders('cases')]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
final class ImageGeometryBench
{
    private string $raw;
    private ImageProcessingOptions $options;
    private GdProcessor $processor;

    /** @param array{operation: string, size: int} $params */
    public function prepare(array $params): void
    {
        $this->processor = new GdProcessor();
        $size = $params['size'];
        $image = imagecreatetruecolor($size, $size);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        for ($y = 0; $y < $size; $y += 32) {
            for ($x = 0; $x < $size; $x += 32) {
                $color = imagecolorallocatealpha($image, $x % 251, $y % 253, ($x + $y) % 255, ($x + $y) % 128);
                imagefilledrectangle($image, $x, $y, $x + 31, $y + 31, $color);
            }
        }
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new RuntimeException('Unable to encode fixture.');
            }
            $this->raw = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $this->options = match ($params['operation']) {
            'fit' => new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::fit(256, 256))),
            'crop' => new ImageProcessingOptions('image/png', ['image/png'], geometry: new ImageGeometryOptions(crop: new ImageCrop(0, 0, 256, 256))),
            'cover' => new ImageProcessingOptions(new GdEncodingOptions('image/jpeg', jpegBackground: new RgbColor(40, 70, 100)), ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::cover(320, 180))),
            'lossless' => new ImageProcessingOptions(new GdEncodingOptions('image/webp', lossless: true), ['image/png'], geometry: new ImageGeometryOptions(resize: ImageResize::fit(256, 256))),
            'combined' => new ImageProcessingOptions('image/webp', ['image/png'], geometry: new ImageGeometryOptions(crop: new ImageCrop(0, 0, 512, 512), resize: ImageResize::exact(128, 128))),
        };
        [$width, $height, $mime] = match ($params['operation']) {
            'fit', 'crop' => [256, 256, 'image/png'],
            'cover' => [320, 180, 'image/jpeg'],
            'lossless' => [256, 256, 'image/webp'],
            'combined' => [128, 128, 'image/webp'],
        };
        $output = $this->processor->process($this->raw, $this->options);
        $header = getimagesizefromstring($output);
        if ($header === false || [$header[0], $header[1], $header['mime']] !== [$width, $height, $mime]) {
            throw new RuntimeException('Unexpected benchmark image dimensions or format.');
        }
        $decoded = imagecreatefromstring($output);
        if ($decoded === false || imagecolorat($decoded, 0, 0) === imagecolorat($decoded, $width - 1, $height - 1)) {
            throw new RuntimeException('Benchmark geometry must preserve variation in the image.');
        }
        if ($params['operation'] === 'crop' && imagecolorat($decoded, 80, 48) !== imagecolorat($image, 80, 48)) {
            throw new RuntimeException('Benchmark crop must preserve the sampled source pixel.');
        }
    }

    public function benchGeometry(): void
    {
        $this->processor->process($this->raw, $this->options);
    }

    /** @return iterable<string, array{operation: string, size: int}> */
    public function cases(): iterable
    {
        foreach (['fit', 'crop', 'cover', 'lossless', 'combined'] as $operation) {
            $target = match ($operation) {
                'cover' => 'image/jpeg',
                'lossless', 'combined' => 'image/webp',
                default => 'image/png',
            };
            if (!(new GdProcessor())->supports('image/png', $target) || ($operation === 'lossless' && !defined('IMG_WEBP_LOSSLESS'))) {
                continue;
            }
            foreach ([1024, 2048] as $size) {
                yield "$operation-$size" => ['operation' => $operation, 'size' => $size];
            }
        }
    }
}
