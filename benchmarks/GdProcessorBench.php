<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Benchmarks;

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use PhpBench\Attributes as Bench;
use RuntimeException;

#[Bench\BeforeMethods('prepare')]
#[Bench\ParamProviders('cases')]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
final class GdProcessorBench
{
    private string $source;
    private ImageProcessingOptions $options;
    private GdProcessor $processor;

    /** @param array{source: string, target: string, size: int} $params */
    public function prepare(array $params): void
    {
        $this->processor = new GdProcessor();
        $size = $params['size'];
        $image = imagecreatetruecolor($size, $size);
        if (!$image instanceof \GdImage) {
            throw new RuntimeException('Unable to allocate fixture.');
        }
        for ($y = 0; $y < $size; $y += 32) {
            for ($x = 0; $x < $size; $x += 32) {
                $color = imagecolorallocate($image, $x % 251, $y % 253, ($x + $y) % 255);
                imagefilledrectangle($image, $x, $y, $x + 31, $y + 31, $color);
            }
        }
        ob_start();
        try {
            $ok = match ($params['source']) {
                'jpeg' => imagejpeg($image, null, 90),
                'png' => imagepng($image, null, 6),
                'webp' => imagewebp($image, null, 90),
                'avif' => imageavif($image, null, 90),
                'bmp' => imagebmp($image),
            };
            $source = ob_get_contents();
            if (!$ok || !is_string($source) || $source === '') {
                throw new RuntimeException('Unable to encode fixture.');
            }
            $this->source = $source;
        } finally {
            ob_end_clean();
        }

        $this->options = new ImageProcessingOptions(new GdEncodingOptions('image/' . $params['target'], quality: $params['target'] === 'png' ? null : 82, compressionLevel: $params['target'] === 'png' ? 6 : null), ['image/' . $params['source']]);
    }

    public function benchProcess(): void
    {
        $this->processor->process($this->source, $this->options);
    }

    /** @return iterable<string, array{source: string, target: string, size: int}> */
    public function cases(): iterable
    {
        foreach (['jpeg', 'png', 'webp', 'avif', 'bmp'] as $source) {
            foreach (['jpeg', 'png', 'webp', 'avif'] as $target) {
                $sourceMime = 'image/' . $source;
                if (!function_exists('image' . $source) || !(new GdProcessor())->supports($sourceMime, 'image/' . $target)) {
                    continue;
                }
                foreach ([128, 1024] as $size) {
                    yield sprintf('%s-%s-%d', $source, $target, $size) => [
                        'source' => $source, 'target' => $target, 'size' => $size,
                    ];
                }
            }
        }
    }
}
