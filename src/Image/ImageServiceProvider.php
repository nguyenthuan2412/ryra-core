<?php

namespace Ryra\Core\Image;

use Ryra\Core\Container\ServiceProvider;

class ImageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('image', function () {
            return new ImageFactory(
                config('image.driver', 'auto'),
                config('image.options', [])
            );
        });
    }

    public function boot(): void
    {
        foreach ((array) config('image.styles', []) as $style => $modifiers) {
            $this->app->get('image')->addStyle($style, $modifiers);
        }
    }
}
