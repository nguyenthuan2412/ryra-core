<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Drivers\GdDriver;
use Ryra\Core\Image\Exceptions\ImageException;

class GdDriverTest extends TestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is not available');
        }

        $this->tmp = sys_get_temp_dir() . '/ryra-gd-' . uniqid();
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

    // ------------------------------------------------------------- helpers

    private function twoTonePng(int $width = 200, int $height = 100): string
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagefilledrectangle($canvas, 0, 0, (int) ($width / 2) - 1, $height - 1, imagecolorallocate($canvas, 255, 0, 0));
        imagefilledrectangle($canvas, (int) ($width / 2), 0, $width - 1, $height - 1, imagecolorallocate($canvas, 0, 0, 255));

        ob_start();
        imagepng($canvas, null);

        return (string) ob_get_clean();
    }

    /** @return array{0:int,1:int} */
    private function sizeOf(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);
        $this->assertIsArray($info, 'encoded bytes are not a valid image');

        return [(int) $info[0], (int) $info[1]];
    }

    /** @return array{0:int,1:int,2:int} */
    private function rgbAt(string $bytes, int $x, int $y): array
    {
        $canvas = imagecreatefromstring($bytes);
        $this->assertInstanceOf(\GdImage::class, $canvas);

        $color = imagecolorat($canvas, $x, $y);

        return [($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF];
    }

    private function alphaAt(string $bytes, int $x, int $y): int
    {
        $canvas = imagecreatefromstring($bytes);
        $this->assertInstanceOf(\GdImage::class, $canvas);

        return imagecolorsforindex($canvas, imagecolorat($canvas, $x, $y))['alpha'];
    }

    private function withOrientation(string $jpeg, int $orientation): string
    {
        $tiff = "II\x2A\x00\x08\x00\x00\x00" . "\x01\x00" . "\x12\x01" . "\x03\x00" . "\x01\x00\x00\x00"
            . pack('v', $orientation) . "\x00\x00" . "\x00\x00\x00\x00";

        $payload = "Exif\x00\x00" . $tiff;

        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    // ----------------------------------------------------------- identity

    public function test_blank_creates_canvas_with_expected_metadata(): void
    {
        $driver = GdDriver::blank(120, 80, '#ffffff');

        $this->assertSame('gd', $driver->name());
        $this->assertSame(120, $driver->width());
        $this->assertSame(80, $driver->height());
        $this->assertSame('png', $driver->sourceFormat());
    }

    public function test_from_bytes_detects_png(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());

        $this->assertSame('png', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_from_bytes_detects_jpeg(): void
    {
        $bytes = GdDriver::blank(200, 100, '#336699')->encode('jpeg');

        $this->assertSame('jpeg', GdDriver::fromBytes($bytes)->sourceFormat());
    }

    public function test_load_reads_file_from_disk(): void
    {
        $path = $this->tmp . '/source.png';
        file_put_contents($path, $this->twoTonePng());

        $driver = GdDriver::load($path);

        $this->assertSame('png', $driver->sourceFormat());
        $this->assertSame([200, 100], [$driver->width(), $driver->height()]);
    }

    public function test_load_missing_file_throws(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('missing or not readable');

        GdDriver::load($this->tmp . '/does-not-exist.jpg');
    }

    public function test_from_bytes_rejects_garbage(): void
    {
        $this->expectException(ImageException::class);

        GdDriver::fromBytes('definitely-not-an-image');
    }

    // ------------------------------------------------------------ geometry

    public function test_resize_fill_uses_exact_dimensions(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->resize(40, 40, 'fill');

        $this->assertSame([40, 40], $this->sizeOf($driver->encode('png')));
    }

    public function test_resize_inside_preserves_aspect_ratio(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->resize(100, 100, 'inside');

        $this->assertSame([100, 50], $this->sizeOf($driver->encode('png')));
    }

    public function test_resize_cover_crops_to_box(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->resize(50, 50, 'cover');

        $this->assertSame([50, 50], $this->sizeOf($driver->encode('png')));
    }

    public function test_resize_contain_pads_with_transparent_background(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->resize(100, 100, 'contain', 'center', 'transparent');

        $bytes = $driver->encode('png');

        $this->assertSame([100, 100], $this->sizeOf($bytes));
        $this->assertSame(127, $this->alphaAt($bytes, 1, 1));
    }

    public function test_resize_rejects_unknown_fit(): void
    {
        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('Unknown fit mode');

        GdDriver::fromBytes($this->twoTonePng())->resize(10, 10, 'squish');
    }

    public function test_crop_extracts_requested_region(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->crop(100, 0, 100, 100);

        $bytes = $driver->encode('png');

        $this->assertSame([100, 100], $this->sizeOf($bytes));
        [$r, $g, $b] = $this->rgbAt($bytes, 10, 10);
        $this->assertSame([0, 0, 255], [$r, $g, $b]);
    }

    public function test_rotate_90_swaps_dimensions(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->rotate(90);

        $this->assertSame([100, 200], [$driver->width(), $driver->height()]);
    }

    public function test_flip_mirrors_horizontally(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->flip();

        [$r, $g, $b] = $this->rgbAt($driver->encode('png'), 10, 10);
        $this->assertSame([0, 0, 255], [$r, $g, $b]);
    }

    public function test_flop_keeps_dimensions(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->flop();

        $this->assertSame([200, 100], $this->sizeOf($driver->encode('png')));
    }

    // --------------------------------------------------------- adjustments

    public function test_greyscale_makes_channels_equal(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->greyscale();

        [$r, $g, $b] = $this->rgbAt($driver->encode('png'), 10, 10);

        $this->assertSame($r, $g);
        $this->assertSame($g, $b);
    }

    public function test_adjustment_chain_produces_valid_output(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->brightness(10);
        $driver->contrast(10);
        $driver->gamma(1.1);
        $driver->colorize(10, 10, 10, 5);
        $driver->blur(10);
        $driver->sharpen(20);

        $this->assertSame([200, 100], $this->sizeOf($driver->encode('png')));
    }

    public function test_gamma_must_be_positive(): void
    {
        $this->expectException(ImageException::class);

        GdDriver::fromBytes($this->twoTonePng())->gamma(0);
    }

    // -------------------------------------------------------------- output

    public function test_png_encode_returns_valid_image(): void
    {
        $bytes = GdDriver::fromBytes($this->twoTonePng())->encode('png');

        $this->assertSame([200, 100], $this->sizeOf($bytes));
        $this->assertSame("\x89PNG", substr($bytes, 0, 4));
    }

    public function test_webp_encode_returns_riff_container(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('this GD build has no WebP support');
        }

        $bytes = GdDriver::fromBytes($this->twoTonePng())->encode('webp', ['quality' => 80]);

        $this->assertSame('RIFF', substr($bytes, 0, 4));
        $this->assertSame('WEBP', substr($bytes, 8, 4));
    }

    public function test_save_writes_file_to_disk(): void
    {
        $path = $this->tmp . '/out.jpg';

        $saved = GdDriver::fromBytes($this->twoTonePng())->save($path, 'jpeg');

        $this->assertTrue($saved);
        $this->assertFileExists($path);
        $this->assertSame([200, 100], $this->sizeOf((string) file_get_contents($path)));
    }

    public function test_load_applies_exif_orientation(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('ext-exif is not available');
        }

        $path = $this->tmp . '/rotated.jpg';
        $jpeg = GdDriver::blank(200, 100, '#336699')->encode('jpeg');
        file_put_contents($path, $this->withOrientation($jpeg, 6));

        $driver = GdDriver::load($path);

        $this->assertSame([100, 200], [$driver->width(), $driver->height()]);
    }

    public function test_destroy_makes_driver_unusable(): void
    {
        $driver = GdDriver::fromBytes($this->twoTonePng());
        $driver->destroy();

        $this->expectException(ImageException::class);
        $this->expectExceptionMessage('destroyed');

        $driver->width();
    }
}
