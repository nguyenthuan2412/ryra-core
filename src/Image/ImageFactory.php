<?php

namespace Ryra\Core\Image;

use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Drivers\GdDriver;
use Ryra\Core\Image\Drivers\ImagickDriver;
use Ryra\Core\Image\Drivers\PixelForgeDriver;
use Ryra\Core\Image\Exceptions\ImageException;

class ImageFactory
{
    protected array $styles = [];

    protected string $engine;

    /** @var class-string<DriverInterface> */
    protected string $driver;

    public function __construct(?string $engine = 'auto', protected array $options = [])
    {
        $this->engine = $this->resolveEngine($engine);
        $this->driver = $this->driverFor($this->engine);
    }

    /**
     * Availability of every known backend, useful for health checks/config.
     *
     * @return array{gd:bool,imagick:bool,pixelforge:bool}
     */
    public static function engines(): array
    {
        return [
            'gd'         => extension_loaded('gd'),
            'imagick'    => extension_loaded('imagick') && class_exists(\Imagick::class),
            'pixelforge' => PixelForgeDriver::isAvailable(),
        ];
    }

    public function engine(): string
    {
        return $this->engine;
    }

    public function addStyle(string $style, array $modifiers): void
    {
        $this->styles[$style] = $modifiers;
    }

    public function getModifiers(string $style): array
    {
        return $this->styles[$style] ?? [];
    }

    public function readFromStorage(string $path): ?Image
    {
        return $this->read(storage_path($path));
    }

    public function read(string $path): ?Image
    {
        if (!is_file($path)) {
            return null;
        }

        return new Image($this->driver::load($path), $this, $path, $this->options);
    }

    public function fromBytes(string $bytes): Image
    {
        return new Image($this->driver::fromBytes($bytes), $this, null, $this->options);
    }

    public function create(int $width, int $height, mixed $background = 'transparent'): Image
    {
        return new Image($this->driver::blank($width, $height, $background), $this, null, $this->options);
    }

    protected function resolveEngine(?string $engine): string
    {
        $name = strtolower(trim((string) ($engine ?? 'auto')));
        $available = self::engines();

        if ($name === '' || $name === 'auto' || $name === 'default') {
            return match (true) {
                $available['pixelforge'] => 'pixelforge',
                $available['imagick']    => 'imagick',
                $available['gd']         => 'gd',
                default                  => throw new ImageException(
                    'No image engine available: install ext-gd, ext-imagick or the pixelforge extension'
                ),
            };
        }

        // Accept legacy/class-string configs such as Intervention's driver FQCNs.
        $resolved = match (true) {
            str_contains($name, 'pixelforge') => 'pixelforge',
            str_contains($name, 'imagick')    => 'imagick',
            str_contains($name, 'gd')         => 'gd',
            default                           => $name,
        };

        if (!array_key_exists($resolved, $available)) {
            throw new ImageException("Unknown image engine: {$engine}");
        }

        if (!$available[$resolved]) {
            throw new ImageException("Image engine '{$resolved}' is not installed");
        }

        return $resolved;
    }

    /**
     * @return class-string<DriverInterface>
     */
    protected function driverFor(string $engine): string
    {
        return match ($engine) {
            'pixelforge' => PixelForgeDriver::class,
            'imagick'    => ImagickDriver::class,
            default      => GdDriver::class,
        };
    }
}
