<?php

declare(strict_types=1);

namespace Componenta\Image\Gd\Internal;

/** Formats implemented and validated by the built-in GD processor. @internal */
enum GdImageFormat: string
{
    case Jpeg = 'image/jpeg';
    case Png = 'image/png';
    case Webp = 'image/webp';
    case Avif = 'image/avif';
    case Bmp = 'image/bmp';

    public function canEncode(): bool
    {
        return $this !== self::Bmp;
    }
}
