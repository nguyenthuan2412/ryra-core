<?php

namespace Ryra\Core\Image\Facade;

use Ryra\Core\Support\Facade;

/**
 * @method static string engine()
 * @method static array engines()
 * @method static void addStyle(string $style, array $modifiers)
 * @method static array getModifiers(string $style)
 * @method static ?\Ryra\Core\Image\Image read(string $path)
 * @method static ?\Ryra\Core\Image\Image readFromStorage(string $path)
 * @method static \Ryra\Core\Image\Image fromBytes(string $bytes)
 * @method static \Ryra\Core\Image\Image create(int $width, int $height, mixed $background = 'transparent')
 *
 * @see \Ryra\Core\Image\ImageFactory
 */
class Image extends Facade
{
    protected static function getFacadeAccessor(): string|object
    {
        return 'image';
    }
}
