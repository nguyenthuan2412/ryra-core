<?php

namespace Ryra\Core\Image\Tests;

use BadMethodCallException;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Http\StreamedResponse;
use Ryra\Core\Image\Exceptions\ImageException;
use Ryra\Core\Image\ImageFactory;

class ImageTest extends TestCase
{
    private ImageFactory $factory;

    private string $tmp;

    private string $source;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is not available');
        }

        $this->factory = new ImageFactory('gd', ['quality' => 80]);
        $this->tmp = sys_get_temp_dir() . '/ryra-image-' . uniqid();
        mkdir($this->tmp, 0777, true);
        $this->source = $this->factory->create(200, 100, '#336699')->encode('jpeg');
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

    /** @return array{0:int,1:int} */
    private function sizeOf(string $bytes): array
    {
        $info = getimagesizefromstring($bytes);
        $this->assertIsArray($info, 'encoded bytes are not a valid image');

        return [(int) $info[0], (int) $info[1]];
    }

    // ------------------------------------------------------------ metadata

    public function test_reports_dimensions_and_format(): void
    {
        $image = $this->factory->fromBytes($this->source);

        $this->assertSame('gd', $image->engine());
        $this->assertSame(200, $image->width());
        $this->assertSame(100, $image->height());
        $this->assertSame([200, 100], $image->size());
        $this->assertEqualsWithDelta(2.0, $image->aspectRatio(), 0.001);
        $this->assertSame('jpeg', $image->format());
    }

    public function test_to_format_changes_reported_output_format(): void
    {
        $this->assertSame('webp', $this->factory->fromBytes($this->source)->toWebp()->format());
        $this->assertSame('png', $this->factory->fromBytes($this->source)->toPng()->format());
    }

    // ------------------------------------------------------------ geometry

    public function test_cover_fills_exact_box(): void
    {
        $this->assertSame([50, 50], $this->sizeOf($this->factory->fromBytes($this->source)->cover(50, 50)->encode('png')));
    }

    public function test_contain_pads_to_box(): void
    {
        $this->assertSame([300, 200], $this->sizeOf(
            $this->factory->fromBytes($this->source)->contain(300, 200, '#ffffff')->encode('png')
        ));
    }

    public function test_resize_infers_missing_side_from_aspect_ratio(): void
    {
        $this->assertSame([100, 50], $this->sizeOf($this->factory->fromBytes($this->source)->resize(100)->encode('png')));
    }

    public function test_resize_requires_at_least_one_dimension(): void
    {
        $this->expectException(ImageException::class);

        $this->factory->fromBytes($this->source)->resize();
    }

    public function test_scale_never_upscales(): void
    {
        $this->assertSame([200, 100], $this->sizeOf($this->factory->fromBytes($this->source)->scale(4000)->encode('png')));
        $this->assertSame([100, 50], $this->sizeOf($this->factory->fromBytes($this->source)->scale(100)->encode('png')));
    }

    public function test_crop_uses_given_region(): void
    {
        $this->assertSame([60, 40], $this->sizeOf(
            $this->factory->fromBytes($this->source)->crop(60, 40, 10, 20)->encode('png')
        ));
    }

    public function test_rotate_90_swaps_dimensions(): void
    {
        $this->assertSame([100, 200], $this->factory->fromBytes($this->source)->rotate(90)->size());
    }

    public function test_flip_and_flop_keep_dimensions(): void
    {
        $image = $this->factory->fromBytes($this->source)->flip()->flop();

        $this->assertSame([200, 100], $image->size());
    }

    public function test_adjustment_chain_keeps_image_valid(): void
    {
        $bytes = $this->factory->fromBytes($this->source)
            ->brightness(10)
            ->contrast(10)
            ->gamma(1.1)
            ->colorize(5, 5, 5, 5)
            ->blur(10)
            ->sharpen(20)
            ->greyscale()
            ->encode('png');

        $this->assertSame([200, 100], $this->sizeOf($bytes));
    }

    // -------------------------------------------------------------- output

    public function test_encode_and_save_round_trip(): void
    {
        $path = $this->tmp . '/out.png';

        $this->factory->fromBytes($this->source)->cover(80, 80)->toPng()->save($path);

        $this->assertFileExists($path);
        $this->assertSame([80, 80], $this->sizeOf((string) file_get_contents($path)));
    }

    public function test_data_uri_has_expected_prefix(): void
    {
        $uri = $this->factory->fromBytes($this->source)->toPng()->dataUri();

        $this->assertStringStartsWith('data:image/png;base64,', $uri);
    }

    public function test_webp_data_uri_when_supported(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('this GD build has no WebP support');
        }

        $uri = $this->factory->fromBytes($this->source)->toWebp(80)->dataUri();

        $this->assertStringStartsWith('data:image/webp;base64,', $uri);
    }

    public function test_gif_encode_when_supported(): void
    {
        if (!function_exists('imagegif')) {
            $this->markTestSkipped('this GD build has no GIF support');
        }

        $info = getimagesizefromstring($this->factory->fromBytes($this->source)->toGif()->encode());

        $this->assertSame(IMAGETYPE_GIF, $info[2]);
    }

    public function test_avif_encode_when_supported(): void
    {
        if (!function_exists('imageavif') || !defined('IMAGETYPE_AVIF')) {
            $this->markTestSkipped('this GD build has no AVIF support');
        }

        $info = getimagesizefromstring($this->factory->fromBytes($this->source)->toAvif(50)->encode());

        $this->assertSame(IMAGETYPE_AVIF, $info[2]);
    }

    // ---------------------------------------------------------------- HTTP

    public function test_response_sets_content_headers_and_cache(): void
    {
        $response = $this->factory->fromBytes($this->source)
            ->cover(64, 64)
            ->toPng()
            ->response(['maxAge' => 60, 'filename' => 'thumb.png']);

        $content = $response->getContent();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('image/png', $response->headers->get('content-type'));
        $this->assertSame((string) strlen($content), $response->headers->get('content-length'));
        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('cache-control'));
        $this->assertNotEmpty($response->headers->get('etag'));
        $this->assertSame('inline; filename="thumb.png"', $response->headers->get('content-disposition'));
    }

    public function test_download_forces_attachment_and_fixes_extension(): void
    {
        $response = $this->factory->fromBytes($this->source)->toJpeg(80)->download('export.png');

        $this->assertSame('image/jpeg', $response->headers->get('content-type'));
        $this->assertSame('attachment; filename="export.jpg"', $response->headers->get('content-disposition'));
    }

    public function test_download_webp_extension_when_supported(): void
    {
        if (!function_exists('imagewebp')) {
            $this->markTestSkipped('this GD build has no WebP support');
        }

        $response = $this->factory->fromBytes($this->source)->toWebp(80)->download('export.png');

        $this->assertSame('image/webp', $response->headers->get('content-type'));
        $this->assertSame('attachment; filename="export.webp"', $response->headers->get('content-disposition'));
    }

    public function test_download_uses_source_filename_when_none_given(): void
    {
        $path = $this->tmp . '/photo.jpg';
        $this->factory->fromBytes($this->source)->save($path);

        $response = $this->factory->read($path)->download();

        $this->assertSame('attachment; filename="photo.jpg"', $response->headers->get('content-disposition'));
    }

    public function test_response_honours_custom_status_and_headers(): void
    {
        $response = $this->factory->fromBytes($this->source)
            ->toPng()
            ->response(['status' => 201, 'headers' => ['X-Test' => 'yes']]);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('yes', $response->headers->get('x-test'));
    }

    public function test_stream_returns_streamed_response(): void
    {
        $response = $this->factory->fromBytes($this->source)->stream(['format' => 'png']);

        $this->assertInstanceOf(StreamedResponse::class, $response);
        $this->assertSame('image/png', $response->headers->get('content-type'));
        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_stream_callback_yields_encoded_bytes(): void
    {
        $response = $this->factory->fromBytes($this->source)->stream(['format' => 'png']);
        $callback = $response->getCallback();

        $this->assertNotNull($callback);

        $bytes = implode('', iterator_to_array($callback()));

        $this->assertStringStartsWith("\x89PNG", $bytes);
    }

    // -------------------------------------------------------------- safety

    public function test_unknown_method_throws(): void
    {
        $this->expectException(BadMethodCallException::class);

        $this->factory->fromBytes($this->source)->thisMethodDoesNotExist();
    }

    public function test_destroyed_image_cannot_be_used(): void
    {
        $image = $this->factory->fromBytes($this->source);
        $image->destroy();

        $this->expectException(ImageException::class);

        $image->width();
    }
}
