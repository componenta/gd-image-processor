<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

/** Validated source metadata, not a decoded image or a public image detector. @internal */
final readonly class SourceImageInfo
{
    public function __construct(
        public GdImageFormat $format,
        public int $width,
        public int $height,
        public ?int $bitsPerPixel,
        public int $orientation,
        public bool $rgbPng,
        public bool $opaqueRgbPng = false,
        public bool $sparseRleBmp = false,
        public ?int $correctedBmpRasterSize = null,
    ) {}
}
