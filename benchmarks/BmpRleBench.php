<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Benchmarks;

use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\Internal\BmpRleStructure;
use Componenta\Image\Processing\ImageProcessingOptions;
use PhpBench\Attributes as Bench;

#[Bench\BeforeMethods('prepare')]
#[Bench\ParamProviders('cases')]
#[Bench\Revs(1)]
#[Bench\Iterations(3)]
final class BmpRleBench
{
    private string $raw;
    private int $size;
    private GdProcessor $processor;
    private ImageProcessingOptions $options;

    /** @param array{depth: int, literal: bool, size: int} $params */
    public function prepare(array $params): void
    {
        $this->size = $params['size'];
        $depth = $params['depth'];
        // Four declared palette entries exercise validation of literal indices.
        $palette = "\x11\x22\x33\0\0\0\xff\0\0\xff\0\0\xff\0\0\0";
        $row = '';
        for ($x = 0; $x < $this->size; $x += 128) {
            if ($params['literal']) {
                $pixels = $depth === 8 ? str_repeat("\x01\x02\x03\x00", 32) : str_repeat("\x12\x30", 32);
                $row .= "\0\x80" . $pixels;
            } else {
                $row .= $depth === 8 ? "\x80\x01" : "\x80\x12";
            }
        }
        $packets = str_repeat($row . "\0\0", $this->size) . "\0\x01";
        $offset = 54 + strlen($palette);
        $this->raw = 'BM' . pack('VvvV', $offset + strlen($packets), 0, 0, $offset)
            . pack('V3v2V6', 40, $this->size, $this->size, 1, $depth, $depth === 8 ? 1 : 2,
                strlen($packets), 0, 0, 4, 0)
            . $palette . $packets;
        $this->processor = new GdProcessor();
        $this->options = new ImageProcessingOptions('image/png', ['image/bmp']);
    }

    public function benchFraming(): void
    {
        BmpRleStructure::assertComplete($this->raw, $this->size, $this->size);
    }

    public function benchProcess(): void
    {
        $this->processor->process($this->raw, $this->options);
    }

    /** @return iterable<string, array{depth: int, literal: bool, size: int}> */
    public function cases(): iterable
    {
        if (!(new GdProcessor())->supports('image/bmp', 'image/png')) {
            return;
        }
        foreach ([4, 8] as $depth) {
            foreach ([false, true] as $literal) {
                foreach ([128, 1024] as $size) {
                    yield sprintf('rle%d-%s-%d', $depth, $literal ? 'literal' : 'encoded', $size) => [
                        'depth' => $depth, 'literal' => $literal, 'size' => $size,
                    ];
                }
            }
        }
    }
}
