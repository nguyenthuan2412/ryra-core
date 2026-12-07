<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Drivers\ImagickDriver;
use Ryra\Core\Image\Exceptions\ImageException;

class ImagickDriverTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!extension_loaded('imagick') || !class_exists(\Imagick::class)) {
            $this->markTestSkipped('ext-imagick is not available');
        }

        $this->tmp = sys_get_temp_dir() . '/ryra-imagick-' . uniqid();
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
        return ImagickDriver::blank(200, 100, '#336699')->encode('jpeg');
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
        $driver = ImagickDriver::blank(120, 80, '#ffffff');

        $this->assertSame('imagick', $driver->name());
        $this->assertSame([120, 80], [$driver->width(), $driver->height()]);
        $this->assertSame('png', $driver->sourceFormat());
    }

    public function test_from_bytes_detects_format(): void
    {
        $driver = ImagickDriver::fromBytes($this->fixture());

        $this->assertSame('jpeg', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_load_reads_file_from_disk(): void
    {
        $path = $this->tmp . '/source.jpg';
        file_put_contents($path, $this->fixture());

        $driver = ImagickDriver::load($path);

        $this->assertSame('jpeg', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_load_missing_file_throws(): void
    {
        $this->expectException(ImageException::class);

        ImagickDriver::load($this->tmp . '/missing.jpg');
    }

    public function test_resize_fill_and_inside(): void
    {
        $fill = ImagickDriver::fromBytes($this->fixture());
        $fill->resize(40, 40, 'fill');
        $this->assertSame([40, 40], $this->sizeOf($fill->encode('png')));

        $inside = ImagickDriver::fromBytes($this->fixture());
        $inside->resize(100, 100, 'inside');
        $this->assertSame([100, 50], $this->sizeOf($inside->encode('png')));
    }

    public function test_resize_cover_and_contain(): void
    {
        $cover = ImagickDriver::fromBytes($this->fixture());
        $cover->resize(50, 50, 'cover');
        $this->assertSame([50, 50], $this->sizeOf($cover->encode('png')));

        $contain = ImagickDriver::fromBytes($this->fixture());
        $contain->resize(100, 100, 'contain');
        $this->assertSame([100, 100], $this->sizeOf($contain->encode('png')));
    }

    public function test_resize_rejects_unknown_fit(): void
    {
        $this->expectException(ImageException::class);

        ImagickDriver::fromBytes($this->fixture())->resize(10, 10, 'squish');
    }

    public function test_crop_and_rotate(): void
    {
        $cropped = ImagickDriver::fromBytes($this->fixture());
        $cropped->crop(100, 0, 100, 100);
        $this->assertSame([100, 100], $this->sizeOf($cropped->encode('png')));

        $rotated = ImagickDriver::fromBytes($this->fixture());
        $rotated->rotate(90);
        $this->assertSame([100, 200], [$rotated->width(), $rotated->height()]);
    }

    public function test_flip_flop_and_adjustments(): void
    {
        $driver = ImagickDriver::fromBytes($this->fixture());
        $driver->flip();
        $driver->flop();
        $driver->brightness(10);
        $driver->contrast(10);
        $driver->gamma(1.1);
        $driver->colorize(10, 10, 10, 5);
        $driver->blur(10);
        $driver->sharpen(20);
        $driver->greyscale();

        $this->assertSame([200, 100], $this->sizeOf($driver->encode('png')));
    }

    public function test_load_applies_exif_orientation(): void
    {
        $path = $this->tmp . '/rotated.jpg';
        file_put_contents($path, $this->withOrientation($this->fixture(), 6));

        $driver = ImagickDriver::load($path);

        $this->assertSame([100, 200], [$driver->width(), $driver->height()]);
    }

    public function test_save_and_destroy(): void
    {
        $path = $this->tmp . '/out.jpg';
        $driver = ImagickDriver::fromBytes($this->fixture());

        $this->assertTrue($driver->save($path, 'jpeg'));
        $this->assertFileExists($path);

        $driver->destroy();

        $this->expectException(ImageException::class);
        $driver->width();
    }
}
