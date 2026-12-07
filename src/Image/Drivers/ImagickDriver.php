<?php

namespace Ryra\Core\Image\Drivers;

use Imagick;
use ImagickPixel;
use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\Support\Color;
use Ryra\Core\Image\Support\Gravity;

/**
 * ImageMagick engine. Used when ext-imagick is available and configured.
 */
final class ImagickDriver implements DriverInterface
{
    protected ?Imagick $canvas;

    public function __construct(Imagick $canvas, protected ?string $format = null)
    {
        $this->canvas = $canvas;
    }

    public static function load(string $path): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImageException("Input file is missing or not readable: {$path}");
        }

        $canvas = new Imagick();
        $canvas->readImage($path);
        static::orient($canvas);

        $format = strtolower($canvas->getImageFormat()) ?: null;

        return new static($canvas, $format === 'jpg' ? 'jpeg' : $format);
    }

    public static function fromBytes(string $bytes): static
    {
        $canvas = new Imagick();
        $canvas->readImageBlob($bytes);
        static::orient($canvas);

        $format = strtolower($canvas->getImageFormat()) ?: null;

        return new static($canvas, $format === 'jpg' ? 'jpeg' : $format);
    }

    public static function blank(int $width, int $height, mixed $background = 'transparent'): static
    {
        $canvas = new Imagick();
        $canvas->newImage(max(1, $width), max(1, $height), static::pixel($background));
        $canvas->setImageFormat('png');

        return new static($canvas, 'png');
    }

    public function width(): int
    {
        return $this->image()->getImageWidth();
    }

    public function height(): int
    {
        return $this->image()->getImageHeight();
    }

    public function name(): string
    {
        return 'imagick';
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
        $canvas = $this->image();
        $sourceWidth = $canvas->getImageWidth();
        $sourceHeight = $canvas->getImageHeight();
        $width = max(1, $width);
        $height = max(1, $height);

        switch ($fit) {
            case 'fill':
                $canvas->resizeImage($width, $height, Imagick::FILTER_LANCZOS, 1, false);
                return;

            case 'inside':
            case 'outside':
                $scale = $fit === 'inside'
                    ? min($width / $sourceWidth, $height / $sourceHeight)
                    : max($width / $sourceWidth, $height / $sourceHeight);

                $canvas->resizeImage(
                    max(1, (int) round($sourceWidth * $scale)),
                    max(1, (int) round($sourceHeight * $scale)),
                    Imagick::FILTER_LANCZOS,
                    1,
                    false
                );
                return;

            case 'cover':
                $targetRatio = $width / $height;

                if ($sourceWidth / $sourceHeight > $targetRatio) {
                    $cropHeight = $sourceHeight;
                    $cropWidth = max(1, (int) round($sourceHeight * $targetRatio));
                } else {
                    $cropWidth = $sourceWidth;
                    $cropHeight = max(1, (int) round($sourceWidth / $targetRatio));
                }

                [$left, $top] = Gravity::offset($position, $sourceWidth, $sourceHeight, $cropWidth, $cropHeight);
                $left = max(0, min($sourceWidth - $cropWidth, $left));
                $top = max(0, min($sourceHeight - $cropHeight, $top));

                $canvas->cropImage($cropWidth, $cropHeight, $left, $top);
                $canvas->setImagePage(0, 0, 0, 0);
                $canvas->resizeImage($width, $height, Imagick::FILTER_LANCZOS, 1, false);
                return;

            case 'contain':
                $scale = min($width / $sourceWidth, $height / $sourceHeight);
                $targetWidth = max(1, (int) round($sourceWidth * $scale));
                $targetHeight = max(1, (int) round($sourceHeight * $scale));

                $canvas->resizeImage($targetWidth, $targetHeight, Imagick::FILTER_LANCZOS, 1, false);
                $canvas->setImageBackgroundColor(static::pixel($background));
                [$left, $top] = Gravity::offset($position, $width, $height, $targetWidth, $targetHeight);
                $canvas->extentImage($width, $height, $left, $top);
                return;
        }

        throw new ImageException("Unknown fit mode: {$fit}");
    }

    public function crop(int $left, int $top, int $width, int $height): void
    {
        $canvas = $this->image();
        $left = max(0, min($left, $canvas->getImageWidth() - 1));
        $top = max(0, min($top, $canvas->getImageHeight() - 1));
        $width = max(1, min($width, $canvas->getImageWidth() - $left));
        $height = max(1, min($height, $canvas->getImageHeight() - $top));

        $canvas->cropImage($width, $height, $left, $top);
        $canvas->setImagePage(0, 0, 0, 0);
    }

    public function rotate(float $angle, mixed $background = 'transparent'): void
    {
        $angle = fmod($angle, 360.0);

        if (abs($angle) < 0.0001) {
            return;
        }

        $this->image()->rotateImage(static::pixel($background), $angle);
    }

    public function flip(): void
    {
        // ImageMagick calls a horizontal mirror "flop".
        $this->image()->flopImage();
    }

    public function flop(): void
    {
        $this->image()->flipImage();
    }

    public function brightness(int $level): void
    {
        $level = max(-100, min(100, $level));
        $this->image()->modulateImage(100 + $level, 100, 100);
    }

    public function contrast(int $level): void
    {
        $level = max(-100, min(100, $level));

        if ($level === 0) {
            return;
        }

        $this->image()->sigmoidalContrastImage($level > 0, 1 + abs($level) / 10, 0);
    }

    public function gamma(float $gamma): void
    {
        if ($gamma <= 0) {
            throw new ImageException('Gamma must be greater than zero');
        }

        $this->image()->gammaImage($gamma);
    }

    public function greyscale(): void
    {
        $this->image()->transformImageColorspace(Imagick::COLORSPACE_GRAY);
    }

    public function colorize(int $red, int $green, int $blue, int $alpha = 0): void
    {
        $alpha = max(0, min(100, $alpha));

        // ImageMagick 7's binding rejects a float opacity string here; pass the
        // opacity as an ImagickPixel, which works across IM6/IM7 builds.
        $this->image()->colorizeImage(
            new ImagickPixel(self::hex($red, $green, $blue)),
            new ImagickPixel(sprintf('rgba(0,0,0,%.3F)', $alpha / 100))
        );
    }

    public function blur(int $amount): void
    {
        $sigma = max(0.1, min(100, $amount) / 10);
        $this->image()->gaussianBlurImage(0, $sigma);
    }

    public function sharpen(int $amount): void
    {
        $amount = max(0, min(100, $amount));

        if ($amount === 0) {
            return;
        }

        $this->image()->unsharpMaskImage(0, 1, $amount / 10, 0);
    }

    public function encode(string $format, array $options = []): string
    {
        $canvas = $this->applyOutput($format, $options);

        return $canvas->getImageBlob();
    }

    public function save(string $path, string $format, array $options = []): bool
    {
        $canvas = $this->applyOutput($format, $options);
        $canvas->writeImage($path);

        clearstatcache(true, $path);

        return is_file($path) && filesize($path) > 0;
    }

    public function destroy(): void
    {
        if ($this->canvas instanceof Imagick) {
            $this->canvas->clear();
            $this->canvas->destroy();
        }

        $this->canvas = null;
    }

    public function __destruct()
    {
        $this->destroy();
    }

    protected static function orient(Imagick $canvas): void
    {
        if (method_exists($canvas, 'autoOrientImage')) {
            $canvas->autoOrientImage();

            return;
        }

        // Older Imagick builds lack autoOrientImage(): apply EXIF orientation manually.
        switch ((int) $canvas->getImageOrientation()) {
            case 2: // TOPRIGHT - mirror horizontally
                $canvas->flopImage();
                break;
            case 3: // BOTTOMRIGHT - 180 degrees
                $canvas->rotateImage(new ImagickPixel('none'), 180);
                break;
            case 4: // BOTTOMLEFT - mirror vertically
                $canvas->flipImage();
                break;
            case 5: // LEFTTOP - transpose
                $canvas->flopImage();
                $canvas->rotateImage(new ImagickPixel('none'), 270);
                break;
            case 6: // RIGHTTOP - 90 degrees clockwise
                $canvas->rotateImage(new ImagickPixel('none'), 90);
                break;
            case 7: // RIGHTBOTTOM - transverse
                $canvas->flopImage();
                $canvas->rotateImage(new ImagickPixel('none'), 90);
                break;
            case 8: // LEFTBOTTOM - 270 degrees clockwise
                $canvas->rotateImage(new ImagickPixel('none'), 270);
                break;
        }

        $canvas->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    }

    protected function applyOutput(string $format, array $options): Imagick
    {
        $canvas = $this->image();
        $canvas->setImageFormat($format);

        $quality = (int) ($options['quality'] ?? 90);
        $canvas->setImageCompressionQuality(max(0, min(100, $quality)));

        if ($format === 'png') {
            $canvas->setOption('png:compression-level', (string) ($options['compressionLevel'] ?? 6));
        }

        if ($options['progressive'] ?? false) {
            $canvas->setInterlaceScheme(Imagick::INTERLACE_PLANE);
        }

        if (($options['strip'] ?? true) === true) {
            $canvas->stripImage();
        }

        return $canvas;
    }

    protected function image(): Imagick
    {
        if (!$this->canvas instanceof Imagick) {
            throw new ImageException('This image has been destroyed');
        }

        return $this->canvas;
    }

    protected static function pixel(mixed $color): ImagickPixel
    {
        [$r, $g, $b, $a] = Color::parse($color);

        return new ImagickPixel(sprintf('rgba(%d,%d,%d,%.3F)', $r, $g, $b, $a));
    }

    protected static function hex(int $red, int $green, int $blue): string
    {
        return sprintf('#%02x%02x%02x', $red, $green, $blue);
    }
}
