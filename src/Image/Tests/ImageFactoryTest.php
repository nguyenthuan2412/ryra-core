<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Contracts\DriverInterface;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\ImageFactory;

class ImageFactoryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is not available');
        }
    }

    public function test_engines_reports_every_backend_as_boolean(): void
    {
        $engines = ImageFactory::engines();

        $this->assertSame(['gd', 'imagick', 'pixelforge'], array_keys($engines));
        $this->assertIsBool($engines['gd']);
        $this->assertIsBool($engines['imagick']);
        $this->assertIsBool($engines['pixelforge']);
        $this->assertTrue($engines['gd']);
    }

    public function test_resolves_explicit_gd_engine(): void
    {
        $this->assertSame('gd', (new ImageFactory('gd'))->engine());
    }

    public function test_resolves_legacy_intervention_class_string_to_gd(): void
    {
        $factory = new ImageFactory('Intervention\\Image\\Drivers\\Gd\\Driver');

        $this->assertSame('gd', $factory->engine());
    }

    public function test_auto_engine_picks_an_installed_backend(): void
    {
        $this->assertContains((new ImageFactory('auto'))->engine(), ['pixelforge', 'imagick', 'gd']);
    }

    public function test_rejects_unknown_engine(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('Unknown image engine');

        new ImageFactory('vips');
    }

    public function test_read_returns_null_for_missing_file(): void
    {
        $this->assertNull((new ImageFactory('gd'))->read('/definitely/missing.jpg'));
    }

    public function test_create_builds_blank_image(): void
    {
        $image = (new ImageFactory('gd'))->create(160, 90, '#ffffff');

        $this->assertSame([160, 90], $image->size());
        $this->assertSame('gd', $image->engine());
    }

    public function test_from_bytes_rejects_invalid_payload(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('Unable to decode image bytes');

        (new ImageFactory('gd', ['fallback' => false]))->fromBytes('nope');
    }

    public function test_styles_are_registered_and_read_back(): void
    {
        $factory = new ImageFactory('gd');
        $factory->addStyle('thumb', ['foo' => ['width' => 100]]);

        $this->assertSame(['foo' => ['width' => 100]], $factory->getModifiers('thumb'));
        $this->assertSame([], $factory->getModifiers('unknown'));
    }

    public function test_falls_back_to_another_engine_when_primary_cannot_decode(): void
    {
        $image = (new FallbackFactory('gd'))->fromBytes('not-an-image-for-the-primary-engine');

        $this->assertSame('stub', $image->engine());
        $this->assertSame([10, 10], $image->size());
    }

    public function test_fallback_can_be_disabled(): void
    {
        $this->expectException(ImageException::class);

        (new NoFallbackFactory('gd'))->fromBytes('not-an-image');
    }
}

// ---------------------------------------------------------------------------
// Stubs used to exercise the fallback without a second real extension
// ---------------------------------------------------------------------------

class StubDriver implements DriverInterface
{
    public function __construct(private int $width = 10, private int $height = 10) {}

    public static function load(string $path): static
    {
        return new static();
    }

    public static function fromBytes(string $bytes): static
    {
        return new static();
    }

    public static function blank(int $width, int $height, mixed $background = 'transparent'): static
    {
        return new static($width, $height);
    }

    public function name(): string
    {
        return 'stub';
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    public function sourceFormat(): ?string
    {
        return null;
    }

    public function resize(int $width, int $height, string $fit = 'fill', string $position = 'center', mixed $background = 'transparent'): void
    {
    }

    public function crop(int $left, int $top, int $width, int $height): void
    {
    }

    public function rotate(float $angle, mixed $background = 'transparent'): void
    {
    }

    public function flip(): void
    {
    }

    public function flop(): void
    {
    }

    public function brightness(int $level): void
    {
    }

    public function contrast(int $level): void
    {
    }

    public function gamma(float $gamma): void
    {
    }

    public function greyscale(): void
    {
    }

    public function colorize(int $red, int $green, int $blue, int $alpha = 0): void
    {
    }

    public function blur(int $amount): void
    {
    }

    public function sharpen(int $amount): void
    {
    }

    public function encode(string $format, array $options = []): string
    {
        return 'stub-bytes';
    }

    public function save(string $path, string $format, array $options = []): bool
    {
        return true;
    }

    public function destroy(): void
    {
    }
}

class FailingDriver extends StubDriver
{
    public static function load(string $path): static
    {
        throw new ImageException('primary engine cannot read: ' . $path);
    }

    public static function fromBytes(string $bytes): static
    {
        throw new ImageException('primary engine cannot decode bytes');
    }

    public function name(): string
    {
        return 'failing';
    }
}

class FallbackFactory extends ImageFactory
{
    protected function resolveEngine(?string $engine): string
    {
        return 'gd';
    }

    protected function driverFor(string $engine): string
    {
        return $engine === 'gd' ? FailingDriver::class : StubDriver::class;
    }

    protected function buildFallbacks(string $primary, bool $enabled): array
    {
        return $enabled ? ['imagick' => StubDriver::class] : [];
    }
}

class NoFallbackFactory extends FallbackFactory
{
    protected function buildFallbacks(string $primary, bool $enabled): array
    {
        return [];
    }
}
