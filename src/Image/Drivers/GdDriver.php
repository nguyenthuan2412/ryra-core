<?php

namespace Ryra\Core\Image\Drivers;

use GdImage;
use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\Support\Color;
use Ryra\Core\Image\Support\Gravity;

/**
 * GD engine.
 *
 * Performance notes:
 *  - decodes straight from the file with the format specific reader (no extra
 *    file_get_contents() copy),
 *  - "cover" and "contain" are resolved in a single imagecopyresampled() call
 *    (crop+scale together) instead of scale-then-crop,
 *  - saving writes straight to disk (no output buffering round trip).
 */
final class GdDriver implements DriverInterface
{
    protected ?GdImage $canvas;

    public function __construct(GdImage $canvas, protected ?string $format = null)
    {
        $this->canvas = $canvas;
    }

    public static function load(string $path): static
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImageException("Input file is missing or not readable: {$path}");
        }

        $info = @getimagesize($path);
        if ($info === false) {
            throw new ImageException("Unsupported or corrupt image: {$path}");
        }

        $type = (int) $info[2];
        $canvas = self::createFromType($type, $path);

        if (!$canvas instanceof GdImage) {
            throw new ImageException(self::decodeError($type, $path));
        }

        return new static(self::prepare($canvas, $path, $type), self::formatFromType($type));
    }

    public static function fromBytes(string $bytes): static
    {
        $info = @getimagesizefromstring($bytes);
        $canvas = @imagecreatefromstring($bytes);

        if ($canvas === false) {
            throw new ImageException('Unable to decode image bytes');
        }

        $format = $info !== false ? self::formatFromType((int) $info[2]) : null;

        return new static(self::prepare($canvas, null, $info !== false ? (int) $info[2] : 0), $format);
    }

    public static function blank(int $width, int $height, mixed $background = 'transparent'): static
    {
        $driver = new static(static::createCanvas($width, $height, $background));

        return $driver;
    }

    public function name(): string
    {
        return 'gd';
    }

    public function width(): int
    {
        return imagesx($this->image());
    }

    public function height(): int
    {
        return imagesy($this->image());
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
        $sourceWidth = $this->width();
        $sourceHeight = $this->height();
        $width = max(1, $width);
        $height = max(1, $height);

        switch ($fit) {
            case 'fill':
                $this->canvas = $this->resample(0, 0, $sourceWidth, $sourceHeight, $width, $height);
                return;

            case 'inside':
            case 'outside':
                $scale = $fit === 'inside'
                    ? min($width / $sourceWidth, $height / $sourceHeight)
                    : max($width / $sourceWidth, $height / $sourceHeight);

                $this->canvas = $this->resample(
                    0,
                    0,
                    $sourceWidth,
                    $sourceHeight,
                    max(1, (int) round($sourceWidth * $scale)),
                    max(1, (int) round($sourceHeight * $scale))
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

                $this->canvas = $this->resample($left, $top, $cropWidth, $cropHeight, $width, $height);
                return;

            case 'contain':
                $scale = min($width / $sourceWidth, $height / $sourceHeight);
                $targetWidth = max(1, (int) round($sourceWidth * $scale));
                $targetHeight = max(1, (int) round($sourceHeight * $scale));

                $canvas = static::createCanvas($width, $height, $background);
                [$left, $top] = Gravity::offset($position, $width, $height, $targetWidth, $targetHeight);

                imagecopyresampled(
                    $canvas,
                    $this->image(),
                    $left,
                    $top,
                    0,
                    0,
                    $targetWidth,
                    $targetHeight,
                    $sourceWidth,
                    $sourceHeight
                );

                $this->canvas = $canvas;
                return;
        }

        throw new ImageException("Unknown fit mode: {$fit}");
    }

    public function crop(int $left, int $top, int $width, int $height): void
    {
        $sourceWidth = $this->width();
        $sourceHeight = $this->height();

        $left = max(0, min($left, $sourceWidth - 1));
        $top = max(0, min($top, $sourceHeight - 1));
        $width = max(1, min($width, $sourceWidth - $left));
        $height = max(1, min($height, $sourceHeight - $top));

        $cropped = imagecrop($this->image(), [
            'x'      => $left,
            'y'      => $top,
            'width'  => $width,
            'height' => $height,
        ]);

        $this->canvas = $cropped instanceof GdImage
            ? $cropped
            : $this->resample($left, $top, $width, $height, $width, $height);
    }

    public function rotate(float $angle, mixed $background = 'transparent'): void
    {
        $angle = fmod($angle, 360.0);

        if (abs($angle) < 0.0001) {
            return;
        }

        [$r, $g, $b, $a] = Color::parse($background);
        $color = imagecolorallocatealpha($this->image(), $r, $g, $b, (int) round((1 - $a) * 127));

        // GD rotates counter-clockwise for positive angles; callers expect clockwise.
        $rotated = imagerotate($this->image(), -$angle, $color);

        if (!$rotated instanceof GdImage) {
            throw new ImageException('Unable to rotate image');
        }

        imagealphablending($rotated, true);
        imagesavealpha($rotated, true);

        $this->canvas = $rotated;
    }

    public function flip(): void
    {
        imageflip($this->image(), IMG_FLIP_HORIZONTAL);
    }

    public function flop(): void
    {
        imageflip($this->image(), IMG_FLIP_VERTICAL);
    }

    public function brightness(int $level): void
    {
        $level = max(-100, min(100, $level));
        imagefilter($this->image(), IMG_FILTER_BRIGHTNESS, (int) round($level * 2.55));
    }

    public function contrast(int $level): void
    {
        $level = max(-100, min(100, $level));
        // GD's contrast filter is inverted: negative values increase contrast.
        imagefilter($this->image(), IMG_FILTER_CONTRAST, -$level);
    }

    public function gamma(float $gamma): void
    {
        if ($gamma <= 0) {
            throw new ImageException('Gamma must be greater than zero');
        }

        imagegammacorrect($this->image(), 1.0, $gamma);
    }

    public function greyscale(): void
    {
        imagefilter($this->image(), IMG_FILTER_GRAYSCALE);
    }

    public function colorize(int $red, int $green, int $blue, int $alpha = 0): void
    {
        $alpha = max(0, min(100, $alpha));
        imagefilter($this->image(), IMG_FILTER_COLORIZE, $red, $green, $blue, (int) round($alpha * 1.27));
    }

    public function blur(int $amount): void
    {
        $iterations = max(1, min(10, (int) ceil(max(1, min(100, $amount)) / 10)));

        for ($i = 0; $i < $iterations; $i++) {
            imagefilter($this->image(), IMG_FILTER_GAUSSIAN_BLUR);
        }
    }

    public function sharpen(int $amount): void
    {
        $strength = max(0, min(100, $amount)) / 100;

        if ($strength === 0.0) {
            return;
        }

        $kernel = [
            [0.0, -$strength, 0.0],
            [-$strength, 1.0 + 4 * $strength, -$strength],
            [0.0, -$strength, 0.0],
        ];

        imageconvolution($this->image(), $kernel, 1.0, 0);
    }

    public function encode(string $format, array $options = []): string
    {
        ob_start();

        try {
            $written = $this->write(null, $format, $options);
            $buffer = ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }

        if (!$written || $buffer === false) {
            throw new ImageException("Unable to encode image as {$format}");
        }

        return $buffer;
    }

    public function save(string $path, string $format, array $options = []): bool
    {
        if (!$this->write($path, $format, $options)) {
            return false;
        }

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

    /**
     * @return bool
     */
    protected function write(?string $path, string $format, array $options): bool
    {
        $canvas = $this->image();
        $quality = max(0, min(100, (int) ($options['quality'] ?? 90)));

        switch ($format) {
            case 'jpeg':
                if ($options['progressive'] ?? false) {
                    imageinterlace($canvas, true);
                }
                return imagejpeg($canvas, $path, $quality);

            case 'png':
                return imagepng($canvas, $path, (int) ($options['compressionLevel'] ?? -1));

            case 'webp':
                if (!function_exists('imagewebp')) {
                    throw new ImageException('WebP is not supported by this GD build');
                }
                return imagewebp(
                    $canvas,
                    $path,
                    ($options['lossless'] ?? false) ? IMG_WEBP_LOSSLESS : $quality
                );

            case 'avif':
                if (!function_exists('imageavif')) {
                    throw new ImageException('AVIF is not supported by this GD build');
                }
                return imageavif($canvas, $path, $quality, (int) ($options['effort'] ?? -1));

            case 'gif':
                return imagegif($canvas, $path);

            case 'bmp':
                return imagebmp($canvas, $path);
        }

        throw new ImageException("Unsupported output format for the GD driver: {$format}");
    }

    protected function image(): GdImage
    {
        if (!$this->canvas instanceof GdImage) {
            throw new ImageException('This image has been destroyed');
        }

        return $this->canvas;
    }

    protected function resample(int $sx, int $sy, int $sw, int $sh, int $dw, int $dh): GdImage
    {
        $canvas = static::createCanvas($dw, $dh, 'transparent');

        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $this->image(), 0, 0, $sx, $sy, $dw, $dh, $sw, $sh);

        return $canvas;
    }

    protected static function createCanvas(int $width, int $height, mixed $background): GdImage
    {
        $width = max(1, $width);
        $height = max(1, $height);

        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);

        imagefill($canvas, 0, 0, static::allocate($canvas, $background));
        imagealphablending($canvas, true);

        return $canvas;
    }

    protected static function allocate(GdImage $canvas, mixed $background): int
    {
        [$r, $g, $b, $a] = Color::parse($background);

        return imagecolorallocatealpha($canvas, $r, $g, $b, (int) round((1 - $a) * 127));
    }

    protected static function prepare(GdImage $canvas, ?string $path, int $type): GdImage
    {
        if (!imageistruecolor($canvas)) {
            imagepalettetotruecolor($canvas);
        }

        imagealphablending($canvas, true);
        imagesavealpha($canvas, true);

        if ($type === IMAGETYPE_JPEG && $path !== null && function_exists('exif_read_data')) {
            return static::autoOrient($canvas, $path);
        }

        return $canvas;
    }

    protected static function autoOrient(GdImage $canvas, string $path): GdImage
    {
        $exif = @exif_read_data($path);
        $orientation = (int) ($exif['Orientation'] ?? 1);

        switch ($orientation) {
            case 2:
                imageflip($canvas, IMG_FLIP_HORIZONTAL);
                break;
            case 3:
                return static::rotateClockwise($canvas, 180);
            case 4:
                imageflip($canvas, IMG_FLIP_VERTICAL);
                break;
            case 5:
                imageflip($canvas, IMG_FLIP_HORIZONTAL);
                return static::rotateClockwise($canvas, 270);
            case 6:
                return static::rotateClockwise($canvas, 90);
            case 7:
                imageflip($canvas, IMG_FLIP_HORIZONTAL);
                return static::rotateClockwise($canvas, 90);
            case 8:
                return static::rotateClockwise($canvas, 270);
        }

        return $canvas;
    }

    protected static function rotateClockwise(GdImage $canvas, float $angle): GdImage
    {
        $rotated = imagerotate($canvas, -$angle, 0);

        if (!$rotated instanceof GdImage) {
            return $canvas;
        }

        imagealphablending($rotated, true);
        imagesavealpha($rotated, true);

        return $rotated;
    }

    protected static function createFromType(int $type, string $path): GdImage|false
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_GIF  => @imagecreatefromgif($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_AVIF => function_exists('imagecreatefromavif') ? @imagecreatefromavif($path) : false,
            IMAGETYPE_BMP  => @imagecreatefrombmp($path),
            default        => false,
        };
    }

    protected static function decodeError(int $type, string $path): string
    {
        return match ($type) {
            IMAGETYPE_AVIF => "AVIF decoding is not supported by this GD build (ext-gd compiled without libavif): {$path}. "
                . 'Install ext-imagick or the pixelforge extension, or rebuild GD with AVIF support',
            IMAGETYPE_WEBP => "WebP decoding is not supported by this GD build: {$path}. "
                . 'Install ext-imagick or rebuild GD with WebP support',
            default => "Unable to decode image: {$path}",
        };
    }

    protected static function formatFromType(int $type): ?string
    {
        return match ($type) {
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG  => 'png',
            IMAGETYPE_GIF  => 'gif',
            IMAGETYPE_WEBP => 'webp',
            IMAGETYPE_AVIF => 'avif',
            IMAGETYPE_BMP  => 'bmp',
            default        => null,
        };
    }
}
