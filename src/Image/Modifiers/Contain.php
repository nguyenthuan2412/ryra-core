<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Contain
{
    public function __construct(
        protected float $width,
        protected float $height,
        protected mixed $background = 'transparent',
        protected string $position = 'center'
    ) {
    }

    public function handle(Image $image, \Closure $next)
    {
        $image->contain($this->width, $this->height, $this->background, $this->position);

        return $next($image);
    }
}
