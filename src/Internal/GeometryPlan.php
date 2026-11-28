<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

/** Resolved source rectangle and output dimensions. @internal */
final readonly class GeometryPlan
{
    public function __construct(
        public int $x,
        public int $y,
        public int $sourceWidth,
        public int $sourceHeight,
        public int $width,
        public int $height,
    ) {}
}
