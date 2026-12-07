<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Blur
{
    public function __construct(protected int $amount = 10) {}

    public function handle(Image $image, \Closure $next)
    {
        $image->blur($this->amount);

        return $next($image);
    }
}
