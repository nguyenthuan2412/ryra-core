<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Drivers\PixelForgeDriver;
use Ryra\Core\Image\Exceptions\ImageException;

class PixelForgeDriverTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!PixelForgeDriver::isAvailable()) {
            $this->markTestSkipped('pixelforge extension is not available');
        }

        $this->tmp = sys_get_temp_dir() . '/ryra-pixelforge-' . uniqid();
        mkdir($this->tmp, 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->tmp) && is_dir($this->tmp)) {
            foreach (glob($this->tmp . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmp);
        }
    }

    private function fixture(): string
    {
        return PixelForgeDriver::blank(200, 100, '#336699')->encode('jpeg');
    }

    private function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "II\x2A\x00\x08\x00\x00\x00" . "\x01\x00" . "\x12\x01" . "\x03\x00" . "\x01\x00\x00\x00"
            . pack('v', $orientation) . "\x00\x00" . "\x00\x00\x00\x00";

        $payload = "Exif\x00\x00" . $tiff;

        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    /** @return array{0:int,1:int} */
    private function sizeOf(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);
        $this->assertIsArray($info, 'encoded bytes are not a valid image');

        return [(int) $info[0], (int) $info[1]];
    }

    public function test_blank_creates_canvas(): void
    {
        $driver = PixelForgeDriver::blank(120, 80, '#ffffff');

        $this->assertSame('pixelforge', $driver->name());
        $this->assertSame([120, 80], [$driver->width(), $driver->height()]);
        $this->assertSame('png', $driver->sourceFormat());
    }

    public function test_from_bytes_detects_format_and_size(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());

        $this->assertSame('jpeg', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_load_reads_file_from_disk(): void
    {
        $path = $this->tmp . '/source.jpg';
        file_put_contents($path, $this->fixture());

        $driver = PixelForgeDriver::load($path);

        $this->assertSame('jpeg', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_load_missing_file_throws(): void
    {
        $this->expectException(ImageException::class);

        PixelForgeDriver::load($this->tmp . '/missing.jpg');
    }

    public function test_resize_fill_inside_cover_and_contain(): void
    {
        $fill = PixelForgeDriver::fromBytes($this->fixture());
        $fill->resize(40, 40, 'fill');
        $this->assertSame([40, 40], $this->sizeOf($fill->encode('png')));

        $inside = PixelForgeDriver::fromBytes($this->fixture());
        $inside->resize(100, 100, 'inside');
        $this->assertSame([100, 50], $this->sizeOf($inside->encode('png')));

        $cover = PixelForgeDriver::fromBytes($this->fixture());
        $cover->resize(50, 50, 'cover');
        $this->assertSame([50, 50], $this->sizeOf($cover->encode('png')));

        $contain = PixelForgeDriver::fromBytes($this->fixture());
        $contain->resize(100, 100, 'contain');
        $this->assertSame([100, 100], $this->sizeOf($contain->encode('png')));
    }

    public function test_crop_tracks_new_dimensions(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());
        $driver->crop(100, 0, 100, 100);

        $this->assertSame([100, 100], [$driver->width(), $driver->height()]);
        $this->assertSame([100, 100], $this->sizeOf($driver->encode('png')));
    }

    public function test_rotate_90_swaps_tracked_dimensions(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());
        $driver->rotate(90);

        $this->assertSame([100, 200], [$driver->width(), $driver->height()]);
    }

    public function test_rotate_45_computes_bounding_box(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());
        $driver->rotate(45);

        $this->assertSame(212, $driver->width());
        $this->assertSame(212, $driver->height());
    }

    public function test_flip_and_flop_keep_dimensions(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());
        $driver->flip();
        $driver->flop();

        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_adjustment_chain_produces_valid_output(): void
    {
        $driver = PixelForgeDriver::fromBytes($this->fixture());
        $driver->brightness(10);
        $driver->contrast(10);
        $driver->gamma(1.1);
        $driver->colorize(10, 10, 10, 5);
        $driver->blur(10);
        $driver->sharpen(20);
        $driver->greyscale();

        $this->assertSame([200, 100], $this->sizeOf($driver->encode('png')));
    }

    public function test_load_applies_exif_orientation_when_exif_is_available(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('ext-exif is not available');
        }

        $path = $this->tmp . '/rotated.jpg';
        file_put_contents($path, $this->withOrientation($this->fixture(), 6));

        $driver = PixelForgeDriver::load($path);

        $this->assertSame([100, 200], [$driver->width(), $driver->height()]);
    }

    public function test_save_and_destroy(): void
    {
        $path = $this->tmp . '/out.jpg';
        $driver = PixelForgeDriver::fromBytes($this->fixture());

        $this->assertTrue($driver->save($path, 'jpeg'));
        $this->assertFileExists($path);

        $driver->destroy();

        $this->expectException(ImageException::class);
        $driver->width();
    }
}
