<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Scale
{
    public function __construct(protected int $width, protected ?int $height = null) {}

    public function handle(Image $image, \Closure $next)
    {
        $image->scale($this->width, $this->height);

        return $next($image);
    }
}
