<?php

namespace Ryra\Core\Image\Drivers;

use PixelForge\Image as PixelForgeImage;
use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\Support\Color;

/**
 * pixelforge engine (libvips). See https://github.com/nguyenthuan2412/pixelforge
 *
 * pixelforge is lazy: no pixels are decoded until the image is encoded, so the
 * whole chain is fused into one libvips pass. It deliberately exposes no
 * width()/height(), and metadata() only describes the *input* header, so this
 * driver tracks the geometry itself while chaining operations.
 *
 * Note: pixelforge follows sharp's semantics, where flip() = vertical mirror
 * and flop() = horizontal. DriverInterface specifies the opposite (Intervention
 * naming), so the two calls are swapped below.
 */
final class PixelForgeDriver implements DriverInterface
{
    /** @var PixelForgeImage|null */
    protected ?object $canvas;

    public function __construct(
        object $canvas,
        protected ?string $format = null,
        protected int $width = 0,
        protected int $height = 0
    ) {
        $this->canvas = $canvas;
    }

    public static function isAvailable(): bool
    {
        return extension_loaded('pixelforge') && class_exists(PixelForgeImage::class);
    }

    public static function load(string $path): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImageException("Input file is missing or not readable: {$path}");
        }

        // Only auto-orient when PHP can read EXIF; otherwise the tracked
        // geometry would no longer match the (unrotated) libvips pipeline.
        $canvas = PixelForgeImage::fromFile($path, ['autoOrient' => function_exists('exif_read_data')]);
        [$format, $width, $height] = self::inspect($canvas, $path);

        return new static($canvas, $format, $width, $height);
    }

    public static function fromBytes(string $bytes): static
    {
        // Buffers carry no file path, so EXIF orientation cannot be inspected
        // reliably; the raw dimensions are kept as-is.
        $canvas = PixelForgeImage::fromBuffer($bytes, ['autoOrient' => false]);
        [$format, $width, $height] = self::inspect($canvas, null);

        return new static($canvas, $format, $width, $height);
    }

    public static function blank(int $width, int $height, mixed $background = 'transparent'): static
    {
        $width = max(1, $width);
        $height = max(1, $height);

        $canvas = PixelForgeImage::create([
            'width'      => $width,
            'height'     => $height,
            'channels'   => 4,
            'background' => $background,
        ]);

        return new static($canvas, 'png', $width, $height);
    }

    public function width(): int
    {
        $this->handle();

        return $this->width;
    }

    public function height(): int
    {
        $this->handle();

        return $this->height;
    }

    public function name(): string
    {
        return 'pixelforge';
    }

    public function sourceFormat(): ?string
    {
        return $this->format;
    }

    public function resize(
        int $width,
        int $height,
        string $fit = 'fill',
        string $position = 'center',
        mixed $background = 'transparent'
    ): void {
        $width = max(1, $width);
        $height = max(1, $height);
        $sourceWidth = $this->width;
        $sourceHeight = $this->height;

        $this->canvas = $this->handle()->resize($width, $height, [
            'fit'        => $fit,
            'position'   => $position,
            'background' => self::colorString($background),
        ]);

        if ($fit === 'inside' || $fit === 'outside') {
            $scale = $fit === 'inside'
                ? min($width / max(1, $sourceWidth), $height / max(1, $sourceHeight))
                : max($width / max(1, $sourceWidth), $height / max(1, $sourceHeight));

            $this->width = max(1, (int) round($sourceWidth * $scale));
            $this->height = max(1, (int) round($sourceHeight * $scale));

            return;
        }

        $this->width = $width;
        $this->height = $height;
    }

    public function crop(int $left, int $top, int $width, int $height): void
    {
        $left = max(0, min($left, $this->width - 1));
        $top = max(0, min($top, $this->height - 1));
        $width = max(1, min($width, $this->width - $left));
        $height = max(1, min($height, $this->height - $top));

        $this->canvas = $this->handle()->extract([
            'left'   => $left,
            'top'    => $top,
            'width'  => $width,
            'height' => $height,
        ]);

        $this->width = $width;
        $this->height = $height;
    }

    public function rotate(float $angle, mixed $background = 'transparent'): void
    {
        $angle = fmod(fmod($angle, 360.0) + 360.0, 360.0);

        if ($angle < 0.0001) {
            return;
        }

        $this->canvas = $this->handle()->rotate($angle, ['background' => self::colorString($background)]);

        if ($angle === 90.0 || $angle === 270.0) {
            [$this->width, $this->height] = [$this->height, $this->width];

            return;
        }

        if ($angle === 180.0) {
            return;
        }

        $radians = deg2rad($angle);
        $cos = abs(cos($radians));
        $sin = abs(sin($radians));

        [$width, $height] = [$this->width, $this->height];

        $this->width = max(1, (int) round($width * $cos + $height * $sin));
        $this->height = max(1, (int) round($width * $sin + $height * $cos));
    }

    /** Horizontal mirror (pixelforge calls this flop). */
    public function flip(): void
    {
        $this->canvas = $this->handle()->flop();
    }

    /** Vertical mirror (pixelforge calls this flip). */
    public function flop(): void
    {
        $this->canvas = $this->handle()->flip();
    }

    public function brightness(int $level): void
    {
        $level = max(-100, min(100, $level));

        $this->canvas = $this->handle()->modulate(['brightness' => 1 + $level / 100]);
    }

    public function contrast(int $level): void
    {
        $level = max(-100, min(100, $level));

        if ($level === 0) {
            return;
        }

        $factor = 1 + $level / 100;
        $this->canvas = $this->handle()->linear($factor, 128 * (1 - $factor));
    }

    public function gamma(float $gamma): void
    {
        if ($gamma <= 0) {
            throw new ImageException('Gamma must be greater than zero');
        }

        $this->canvas = $this->handle()->gamma($gamma);
    }

    public function greyscale(): void
    {
        $this->canvas = $this->handle()->greyscale();
    }

    public function colorize(int $red, int $green, int $blue, int $alpha = 0): void
    {
        // libvips has no additive per-channel filter; tint() is the closest native op.
        $this->canvas = $this->handle()->tint(self::colorString([$red, $green, $blue]));
    }

    public function blur(int $amount): void
    {
        $this->canvas = $this->handle()->blur(max(0.3, min(100, $amount) / 10));
    }

    public function sharpen(int $amount): void
    {
        $amount = max(0, min(100, $amount));

        if ($amount === 0) {
            return;
        }

        $this->canvas = $this->handle()->sharpen(['sigma' => max(0.3, $amount / 10)]);
    }

    public function encode(string $format, array $options = []): string
    {
        return $this->applyOutput($format, $options)->toBuffer();
    }

    public function save(string $path, string $format, array $options = []): bool
    {
        $this->applyOutput($format, $options)->toFile($path);

        clearstatcache(true, $path);

        return is_file($path) && filesize($path) > 0;
    }

    public function destroy(): void
    {
        $this->canvas = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    protected function applyOutput(string $format, array $options): object
    {
        $options = array_filter($options, static fn ($value) => $value !== null);

        return $this->handle()->toFormat($format, $options);
    }

    /**
     * pixelforge only accepts named colours, hex or [r, g, b, a] arrays.
     */
    protected static function colorString(mixed $color): string
    {
        [$r, $g, $b, $a] = Color::parse($color);

        if ($a >= 1.0) {
            return sprintf('#%02x%02x%02x', $r, $g, $b);
        }

        return sprintf('#%02x%02x%02x%02x', $r, $g, $b, (int) round($a * 255));
    }

    protected function handle(): object
    {
        if ($this->canvas === null) {
            throw new ImageException('This image has been destroyed');
        }

        return $this->canvas;
    }

    /**
     * Reads the input header once: output format + pixel dimensions.
     *
     * metadata() describes the untouched input, so EXIF orientations 5..8
     * (90/270 degree rotations) must swap the reported width and height
     * because load() enables pixelforge's autoOrient.
     *
     * @return array{0:?string,1:int,2:int}
     */
    protected static function inspect(object $canvas, ?string $path): array
    {
        $metadata = $canvas->metadata();

        $format = isset($metadata['format']) ? strtolower((string) $metadata['format']) : null;
        $format = $format === 'jpg' ? 'jpeg' : $format;
        $width = (int) ($metadata['width'] ?? 0);
        $height = (int) ($metadata['height'] ?? 0);

        if ($path !== null && function_exists('exif_read_data') && $width > 0 && $height > 0) {
            $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);

            if (in_array($orientation, [5, 6, 7, 8], true)) {
                [$width, $height] = [$height, $width];
            }
        }

        return [$format, $width, $height];
    }
}
