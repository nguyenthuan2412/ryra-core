<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class ToJpeg
{
    public function __construct(protected int $quality = 90, protected bool $progressive = false) {}

    public function handle(Image $image, \Closure $next)
    {
        $image->toJpeg($this->quality, $this->progressive);

        return $next($image);
    }
}
