<?php

namespace Ryra\Core\Image\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Image\Image;
use Ryra\Core\Image\ImageFactory;
use Ryra\Core\Image\Modifiers\Blur;
use Ryra\Core\Image\Modifiers\Brightness;
use Ryra\Core\Image\Modifiers\Colorize;
use Ryra\Core\Image\Modifiers\Contain;
use Ryra\Core\Image\Modifiers\Contrast;
use Ryra\Core\Image\Modifiers\Cover;
use Ryra\Core\Image\Modifiers\Crop;
use Ryra\Core\Image\Modifiers\Flip;
use Ryra\Core\Image\Modifiers\Flop;
use Ryra\Core\Image\Modifiers\Gamma;
use Ryra\Core\Image\Modifiers\Greyscale;
use Ryra\Core\Image\Modifiers\Resize;
use Ryra\Core\Image\Modifiers\Rotate;
use Ryra\Core\Image\Modifiers\Scale;
use Ryra\Core\Image\Modifiers\Sharpen;
use Ryra\Core\Image\Modifiers\ToJpeg;
use Ryra\Core\Image\Modifiers\ToWebp;

class ModifiersTest extends TestCase
{
    private ImageFactory $factory;

    private string $source;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is not available');
        }

        $this->factory = new ImageFactory('gd');
        $this->source = $this->factory->create(200, 100, '#336699')->encode('jpeg');
    }

    private function apply(object $modifier): Image
    {
        $image = $this->factory->fromBytes($this->source);

        return $modifier->handle($image, static fn (Image $next) => $next);
    }

    public function test_geometry_modifiers(): void
    {
        $this->assertSame([120, 60], $this->apply(new Resize(120, 60))->size());
        $this->assertSame([100, 50], $this->apply(new Scale(100))->size());
        $this->assertSame([50, 50], $this->apply(new Cover(50, 50))->size());
        $this->assertSame([300, 200], $this->apply(new Contain(300, 200, '#ffffff'))->size());
        $this->assertSame([60, 40], $this->apply(new Crop(60, 40, 10, 10))->size());
        $this->assertSame([100, 200], $this->apply(new Rotate(90, 'white'))->size());
    }

    public function test_adjustment_modifiers_keep_dimensions(): void
    {
        $modifiers = [
            new Brightness(10),
            new Contrast(10),
            new Colorize(10, 20, 30, 5),
            new Blur(10),
            new Sharpen(20),
            new Gamma(1.2),
            new Greyscale(),
            new Flip(),
            new Flop(),
        ];

        foreach ($modifiers as $modifier) {
            $this->assertSame([200, 100], $this->apply($modifier)->size(), $modifier::class);
        }
    }

    public function test_output_modifiers_set_format(): void
    {
        $this->assertSame('jpeg', $this->apply(new ToJpeg(80))->format());
        $this->assertSame('webp', $this->apply(new ToWebp(80))->format());
    }
}
