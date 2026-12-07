<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Crop
{
    public function __construct(
        protected int $width,
        protected int $height,
        protected int $left = 0,
        protected int $top = 0
    ) {
    }

    public function handle(Image $image, \Closure $next)
    {
        $image->crop($this->width, $this->height, $this->left, $this->top);

        return $next($image);
    }
}
