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

    /** @var array<string, class-string<DriverInterface>> */
    protected array $fallbacks = [];

    public function __construct(?string $engine = 'auto', protected array $options = [])
    {
        $this->engine = $this->resolveEngine($engine);
        $this->driver = $this->driverFor($this->engine);
        $this->fallbacks = $this->buildFallbacks(
            $this->engine,
            (bool) ($this->options['fallback'] ?? true)
        );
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

        return $this->open($path, static fn (string $driver) => $driver::load($path));
    }

    public function fromBytes(string $bytes): Image
    {
        return $this->open(null, static fn (string $driver) => $driver::fromBytes($bytes));
    }

    public function create(int $width, int $height, mixed $background = 'transparent'): Image
    {
        return new Image($this->driver::blank($width, $height, $background), $this, null, $this->options);
    }

    /**
     * Tries the configured engine first, then every other installed engine.
     * A GD build without libavif cannot read AVIF, but Imagick or pixelforge
     * can, so the fallback keeps such files working transparently.
     *
     * @param callable(class-string<DriverInterface>): DriverInterface $loader
     */
    protected function open(?string $path, callable $loader): Image
    {
        $errors = [];

        foreach (array_merge([$this->driver], $this->fallbacks) as $driver) {
            try {
                return new Image($loader($driver), $this, $path, $this->options);
            } catch (ImageException $e) {
                $errors[] = $e->getMessage();
            }
        }

        throw new ImageException(
            ($path !== null ? "Unable to open image: {$path}. " : 'Unable to decode image bytes. ')
            . implode(' | ', $errors)
        );
    }

    /**
     * @return array<string, class-string<DriverInterface>>
     */
    protected function buildFallbacks(string $primary, bool $enabled): array
    {
        if (!$enabled) {
            return [];
        }

        $available = self::engines();
        $fallbacks = [];

        foreach (['pixelforge', 'imagick', 'gd'] as $name) {
            if ($name === $primary || !$available[$name]) {
                continue;
            }

            $fallbacks[$name] = $this->driverFor($name);
        }

        return $fallbacks;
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
