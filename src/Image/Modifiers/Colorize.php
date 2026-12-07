<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Colorize
{
    public function __construct(
        protected int $red,
        protected int $green,
        protected int $blue,
        protected int $alpha = 0
    ) {
    }

    public function handle(Image $image, \Closure $next)
    {
        $image->colorize($this->red, $this->green, $this->blue, $this->alpha);

        return $next($image);
    }
}
