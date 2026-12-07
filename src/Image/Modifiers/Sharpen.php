<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Sharpen
{
    public function __construct(protected int $amount = 10) {}

    public function handle(Image $image, \Closure $next)
    {
        $image->sharpen($this->amount);

        return $next($image);
    }
}
