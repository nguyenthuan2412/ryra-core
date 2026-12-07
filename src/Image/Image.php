<?php

namespace Ryra\Core\Image;

use BadMethodCallException;
use DateTimeImmutable;
use Ryra\Core\App;
use Ryra\Core\Http\Response;
use Ryra\Core\Http\StreamedResponse;
use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\Modifiers\ToWebp;
use Ryra\Core\Pipeline\Pipeline;

/**
 * Fluent image wrapper.
 *
 * Layout maths (aspect ratios, fit modes, format inference) lives here; every
 * pixel operation is delegated exactly once to the underlying driver, so the
 * call chain never goes deeper than Image -> Driver.
 */
class Image
{
    protected ?string $outputFormat = null;

    protected array $outputOptions = [];

    public function __construct(
        protected DriverInterface $driver,
        protected ?ImageFactory $factory = null,
        protected ?string $filePath = null,
        protected array $options = []
    ) {
    }

    // ---------------------------------------------------------------- info

    public function driver(): DriverInterface
    {
        return $this->driver;
    }

    public function path(): ?string
    {
        return $this->filePath;
    }

    /** Engine actually handling this image (may differ from the configured one when a fallback kicked in). */
    public function engine(): string
    {
        return $this->driver->name();
    }

    public function width(): int
    {
        return $this->driver->width();
    }

    public function height(): int
    {
        return $this->driver->height();
    }

    /** @return array{0:int,1:int} */
    public function size(): array
    {
        return [$this->width(), $this->height()];
    }

    public function aspectRatio(): float
    {
        $height = $this->height();

        return $height > 0 ? $this->width() / $height : 1.0;
    }

    public function format(): string
    {
        return $this->outputFormat ?? $this->driver->sourceFormat() ?? 'png';
    }

    // ------------------------------------------------------------ geometry

    /**
     * @param array{fit?:string,position?:string,gravity?:string,background?:mixed,withoutEnlargement?:bool} $options
     */
    public function resize(?int $width = null, ?int $height = null, array $options = []): static
    {
        $sourceWidth = $this->width();
        $sourceHeight = $this->height();

        if ($width === null && $height === null) {
            throw new ImageException('resize() requires a width, a height, or both');
        }

        if ($width === null) {
            $width = (int) max(1, round($height * $sourceWidth / max(1, $sourceHeight)));
        } elseif ($height === null) {
            $height = (int) max(1, round($width * $sourceHeight / max(1, $sourceWidth)));
        }

        $width = (int) max(1, $width);
        $height = (int) max(1, $height);

        if (($options['withoutEnlargement'] ?? false) && $width >= $sourceWidth && $height >= $sourceHeight) {
            return $this;
        }

        $this->driver->resize(
            $width,
            $height,
            $options['fit'] ?? 'fill',
            $options['position'] ?? ($options['gravity'] ?? 'center'),
            $options['background'] ?? 'transparent'
        );

        return $this;
    }

    /** Fit inside the box, never upscale. */
    public function scale(int $width, ?int $height = null): static
    {
        return $this->resize($width, $height, ['fit' => 'inside', 'withoutEnlargement' => true]);
    }

    /** Fill the box, cropping the overflow. */
    public function cover(int|float $width, int|float $height, string $position = 'center'): static
    {
        return $this->resize((int) $width, (int) $height, ['fit' => 'cover', 'position' => $position]);
    }

    /** Fit inside the box, padding with the background colour. */
    public function contain(
        int|float $width,
        int|float $height,
        mixed $background = 'transparent',
        string $position = 'center'
    ): static {
        return $this->resize((int) $width, (int) $height, [
            'fit'        => 'contain',
            'position'   => $position,
            'background' => $background,
        ]);
    }

    public function crop(int $width, int $height, int $left = 0, int $top = 0): static
    {
        $this->driver->crop($left, $top, $width, $height);

        return $this;
    }

    /** Clockwise rotation; the canvas grows to fit. */
    public function rotate(float $angle, mixed $background = 'transparent'): static
    {
        $this->driver->rotate($angle, $background);

        return $this;
    }

    /** Mirror horizontally. */
    public function flip(): static
    {
        $this->driver->flip();

        return $this;
    }

    /** Mirror vertically. */
    public function flop(): static
    {
        $this->driver->flop();

        return $this;
    }

    // ----------------------------------------------------------- adjustments

    /** @param int $level -100 (darker) .. 100 (brighter) */
    public function brightness(int $level): static
    {
        $this->driver->brightness($level);

        return $this;
    }

    /** @param int $level -100 .. 100 */
    public function contrast(int $level): static
    {
        $this->driver->contrast($level);

        return $this;
    }

    public function gamma(float $gamma): static
    {
        $this->driver->gamma($gamma);

        return $this;
    }

    public function greyscale(): static
    {
        $this->driver->greyscale();

        return $this;
    }

    /** @param int $alpha 0 .. 100 */
    public function colorize(int $red, int $green, int $blue, int $alpha = 0): static
    {
        $this->driver->colorize($red, $green, $blue, $alpha);

        return $this;
    }

    /** @param int $amount 0 .. 100 */
    public function blur(int $amount = 1): static
    {
        $this->driver->blur($amount);

        return $this;
    }

    /** @param int $amount 0 .. 100 */
    public function sharpen(int $amount = 10): static
    {
        $this->driver->sharpen($amount);

        return $this;
    }

    // --------------------------------------------------------------- output

    public function toFormat(string $format, array $options = []): static
    {
        $this->outputFormat = self::normaliseFormat($format);
        $this->outputOptions = array_merge($this->outputOptions, $options);

        return $this;
    }

    public function toWebp(?int $quality = 75, ?bool $strip = null): static
    {
        return $this->toFormat('webp', array_filter(
            ['quality' => $quality, 'strip' => $strip],
            static fn ($value) => $value !== null
        ));
    }

    public function toJpeg(?int $quality = 90, bool $progressive = false): static
    {
        return $this->toFormat('jpeg', ['quality' => $quality, 'progressive' => $progressive]);
    }

    public function toPng(?int $compressionLevel = 6): static
    {
        return $this->toFormat('png', ['compressionLevel' => $compressionLevel]);
    }

    public function toAvif(?int $quality = 50): static
    {
        return $this->toFormat('avif', ['quality' => $quality]);
    }

    public function toGif(): static
    {
        return $this->toFormat('gif');
    }

    public function encode(?string $format = null, array $options = []): string
    {
        return $this->driver->encode(
            self::normaliseFormat($format ?? $this->format()),
            $this->mergeOptions($options)
        );
    }

    public function save(string $path, array $options = []): bool
    {
        $format = self::normaliseFormat(
            $this->outputFormat ?? self::formatFromPath($path) ?? 'png'
        );

        if (!$this->driver->save($path, $format, $this->mergeOptions($options))) {
            throw new ImageException("Unable to write image: {$path}");
        }

        return true;
    }

    public function dataUri(?string $format = null, array $options = []): string
    {
        $format = self::normaliseFormat($format ?? $this->format());

        return 'data:' . self::mimeType($format) . ';base64,' . base64_encode($this->encode($format, $options));
    }

    /**
     * Encode and return an Http\Response ready to be sent to the client.
     *
     * Options: format, encode (array), status, headers (array), maxAge (seconds),
     * public (bool), filename (string), download (bool).
     */
    public function response(array $options = []): Response
    {
        $format = self::normaliseFormat($options['format'] ?? $this->format());
        $bytes = $this->encode($format, $options['encode'] ?? []);

        $headers = array_merge([
            'Content-Type'   => self::mimeType($format),
            'Content-Length' => (string) strlen($bytes),
        ], $options['headers'] ?? []);

        $response = new Response($bytes, (int) ($options['status'] ?? Response::HTTP_OK), $headers);

        if (isset($options['maxAge'])) {
            $response->setCache([
                'public'  => (bool) ($options['public'] ?? true),
                'max_age' => (int) $options['maxAge'],
            ]);
            $response->setEtag(md5($bytes));

            if ($this->filePath !== null && is_file($this->filePath)) {
                $response->setLastModified(new DateTimeImmutable('@' . filemtime($this->filePath)));
            }
        }

        $filename = (string) ($options['filename'] ?? '');

        if ($filename !== '') {
            $filename = self::ensureExtension($filename, $format);
            $disposition = ($options['download'] ?? false) ? 'attachment' : 'inline';
            $response->withHeader(
                'Content-Disposition',
                sprintf('%s; filename="%s"', $disposition, addcslashes($filename, '"\\'))
            );
        }

        return $response;
    }

    /**
     * Same as response(), but the encoding only runs when the response is sent.
     */
    public function stream(array $options = []): StreamedResponse
    {
        $format = self::normaliseFormat($options['format'] ?? $this->format());

        return new StreamedResponse(
            function () use ($format, $options) {
                yield $this->encode($format, $options['encode'] ?? []);
            },
            (int) ($options['status'] ?? Response::HTTP_OK),
            array_merge(['Content-Type' => self::mimeType($format)], $options['headers'] ?? [])
        );
    }

    /**
     * Convenience wrapper around response() with an attachment disposition.
     */
    public function download(string $filename = '', array $options = []): Response
    {
        return $this->response(array_merge($options, [
            'download' => true,
            'filename' => $filename !== '' ? $filename : basename((string) $this->filePath),
        ]));
    }

    public function destroy(): void
    {
        $this->driver->destroy();
    }

    public function __destruct()
    {
        $this->destroy();
    }

    public function __call(string $name, array $arguments): mixed
    {
        throw new BadMethodCallException(sprintf('Call to undefined method %s::%s()', static::class, $name));
    }

    // ----------------------------------------------------------- style flow

    public function buildImage(string $style): string|false
    {
        if ($this->factory === null) {
            throw new ImageException('This image was not created by an ImageFactory');
        }

        $modifiers = $this->factory->getModifiers($style);
        $uriStyleImage = $this->getUriImageStyle($style, $modifiers);
        $pathStyleImage = join_paths(storage_path(), $uriStyleImage);

        if (file_exists($pathStyleImage)) {
            return DS . $uriStyleImage;
        }

        foreach ($modifiers as $class => &$parameters) {
            $parameters = App::make($class, $parameters);
        }
        unset($parameters);

        $image = (new Pipeline)
            ->send($this)
            ->through(array_values($modifiers))
            ->thenReturn();

        if ($this->saveImage($image, $pathStyleImage)) {
            return DS . $uriStyleImage;
        }

        return false;
    }

    protected function saveImage(Image $image, string $filePath): bool
    {
        $dirFile = dirname($filePath);

        if (!is_dir($dirFile)) {
            $lockFile = sys_get_temp_dir() . '/' . uniqid('image-', true) . '.lock';
            $fp = fopen($lockFile, 'w+');

            if ($fp !== false && flock($fp, LOCK_EX)) {
                if (!is_dir($dirFile)) {
                    mkdir($dirFile, 0755, true);
                }
                flock($fp, LOCK_UN);
            }

            if (is_resource($fp)) {
                fclose($fp);
            }

            @unlink($lockFile);
        }

        $image->save($filePath);

        clearstatcache(true, $filePath);

        return file_exists($filePath);
    }

    protected function getUriImageStyle(string &$style, array &$modifiers): string
    {
        $pathOriginal = $this->filePath ?? '';

        $pathOriginal = match (true) {
            isset($modifiers[ToWebp::class]) => $this->replaceExtension($pathOriginal, 'webp'),
            default => $pathOriginal
        };

        $publicPath = storage_path('public');

        return join_paths(
            'public',
            '.images',
            $style,
            ltrim(str_replace($publicPath, '', $pathOriginal), '/')
        );
    }

    protected function replaceExtension(string $filename, string $newExt): string
    {
        $info = pathinfo($filename);

        return
            ($info['dirname'] !== '' ? $info['dirname'] . DIRECTORY_SEPARATOR : '') .
            $info['filename'] . '.' . $newExt;
    }

    // -------------------------------------------------------------- helpers

    protected function mergeOptions(array $options): array
    {
        return array_merge($this->options, $this->outputOptions, $options);
    }

    protected static function normaliseFormat(string $format): string
    {
        return match (strtolower(trim($format))) {
            'jpg', 'jpe'   => 'jpeg',
            'tif'          => 'tiff',
            default        => strtolower(trim($format)),
        };
    }

    /**
     * Keeps Content-Disposition honest: a WebP payload must not be named .png.
     */
    protected static function ensureExtension(string $filename, string $format): string
    {
        $expected = $format === 'jpeg'
            ? ['jpg', 'jpeg', 'jpe']
            : ($format === 'tiff' ? ['tiff', 'tif'] : [$format]);

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($extension === '') {
            return $filename . '.' . ($format === 'jpeg' ? 'jpg' : $format);
        }

        if (in_array($extension, $expected, true)) {
            return $filename;
        }

        $dot = strrpos($filename, '.');

        return ($dot !== false ? substr($filename, 0, $dot) : $filename)
            . '.' . ($format === 'jpeg' ? 'jpg' : $format);
    }

    protected static function mimeType(string $format): string
    {
        return match ($format) {
            'jpeg' => 'image/jpeg',
            'png'  => 'image/png',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'bmp'  => 'image/bmp',
            'tiff' => 'image/tiff',
            default => 'application/octet-stream',
        };
    }

    protected static function formatFromPath(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return $extension !== '' ? self::normaliseFormat($extension) : null;
    }
}
