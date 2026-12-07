<?php

namespace Ryra\Core\Image\Modifiers;

use Ryra\Core\Image\Image;

class Resize
{
    public function __construct(
        protected ?int $width = null,
        protected ?int $height = null,
        protected string $fit = 'fill',
        protected string $position = 'center',
        protected mixed $background = 'transparent'
    ) {
    }

    public function handle(Image $image, \Closure $next)
    {
        $image->resize($this->width, $this->height, [
            'fit'        => $this->fit,
            'position'   => $this->position,
            'background' => $this->background,
        ]);

        return $next($image);
    }
}
