# Image

Thin, multi-engine image processing. No third-party image library is required.

| Engine | Requirement | Notes |
|---|---|---|
| `pixelforge` | [pixelforge](https://github.com/nguyenthuan2412/pixelforge) extension (libvips, PHP 8.4/8.5) | Fastest and lowest memory; lazy pipeline, EXIF auto-orient, all formats |
| `imagick` | `ext-imagick` | Good quality; slower on large files |
| `gd` | `ext-gd` (bundled with PHP) | Always available; single-pass crop+scale, WebP/AVIF when the GD build supports it |

`auto` (the default) picks `pixelforge` → `imagick` → `gd`, whichever is installed.
On PHP 8.3 or older pixelforge cannot be installed, so `auto` falls back to
`imagick`/`gd` automatically — no config change needed.

If the configured engine cannot decode a file (for example GD compiled without
libavif cannot read AVIF), the factory retries with every other installed engine
before failing. Disable with `'fallback' => false` in `image.options`. The engine
that actually handled the image is available via `$image->engine()`.

## Configuration

```php
// config/image.php
return [
    'driver'  => 'auto',      // 'pixelforge' | 'imagick' | 'gd' | 'auto'
    'options' => [            // default encoding options
        'quality' => 85,
    ],
    'styles'  => [
        'thumb' => [
            \Ryra\Core\Image\Modifiers\Cover::class => ['width' => 200, 'height' => 200],
            \Ryra\Core\Image\Modifiers\ToWebp::class => ['quality' => 80],
        ],
    ],
];
```

## Usage

```php
use Ryra\Core\Image\Facade\Image;

// Fluent processing (one delegation hop per operation)
$path = Image::read(storage_path('uploads/photo.jpg'))
    ->cover(600, 400, 'center')   // fill + crop in a single resample
    ->brightness(5)
    ->sharpen(20)
    ->toWebp(82)
    ->save(storage_path('public/thumbs/photo.webp'));

// Buffers and blank canvases
$bytes = Image::fromBytes($upload)->scale(1280)->toJpeg(85)->encode();
$png   = Image::create(300, 200, '#0f172a')->encode('png');

// Return an Http\Response straight to the client (Content-Type/Length, ETag,
// Cache-Control, Content-Disposition are set for you)
return Image::read(storage_path('uploads/photo.jpg'))
    ->cover(1200, 630)
    ->toWebp(82)
    ->response(['maxAge' => 31536000, 'filename' => 'og.webp']);

// Same, but encoding runs when the response is sent
return Image::read($path)->scale(1920)->stream(['format' => 'jpeg', 'encode' => ['quality' => 80]]);

// Force a download
return Image::read($path)->toPng()->download('export.png');

// Pre-rendered styles with on-disk cache
echo Image::read(storage_path('uploads/photo.jpg'))->buildImage('thumb'); // /public/.images/thumb/uploads/photo.webp
```

### API

| Group | Methods |
|---|---|
| Info | `width()`, `height()`, `size()`, `aspectRatio()`, `format()` |
| Geometry | `resize($w, $h, $options)`, `scale($w, $h)`, `cover($w, $h, $position)`, `contain($w, $h, $bg, $position)`, `crop($w, $h, $left, $top)`, `rotate($angle, $bg)`, `flip()`, `flop()` |
| Adjust | `brightness($level)`, `contrast($level)`, `gamma($g)`, `greyscale()`, `colorize($r, $g, $b, $alpha)`, `blur($amount)`, `sharpen($amount)` |
| Output | `toFormat($format, $options)`, `toWebp()`, `toJpeg()`, `toPng()`, `toAvif()`, `toGif()`, `encode($format, $options)`, `save($path)`, `dataUri()` |
| HTTP | `response($options)`, `stream($options)`, `download($filename, $options)` — return `Ryra\Core\Http\Response` / `StreamedResponse` |

`response()` options: `format`, `encode` (encoding options), `status`, `headers`, `maxAge`
(seconds), `public` (bool), `filename`, `download` (bool).

`resize()` options: `fit` = `fill` (default), `cover`, `contain`, `inside`, `outside`;
`position`/`gravity` = `center`, `north`, `northeast`, ... `southeast`;
`background` accepts `'#rrggbb'`, `'#rrggbbaa'`, `[r, g, b, a]`, `'transparent'`;
`withoutEnlargement` = `true` to skip upscaling.

Encoding options are engine-agnostic: `quality`, `progressive`, `compressionLevel`,
`lossless`, `effort`, `strip`.

### EXIF auto-orient

`read()` (file input) applies EXIF orientation on every engine. GD and pixelforge
read the orientation through PHP's `exif` extension, so install it if you serve
phone photos; without it pixelforge disables `autoOrient` to keep the reported
dimensions truthful. `fromBytes()` never auto-orients (no reliable EXIF source).

### Unsupported / approximate operations

- `colorize()` is additive on GD, `colorizeImage()` on Imagick and `tint()` on
  pixelforge (libvips has no per-channel additive filter), so results differ slightly.
- `contrast()` on Imagick and pixelforge is an approximation (`sigmoidalContrastImage()`
  and `linear()`); GD uses its native contrast filter.
- pixelforge has no `strip` option: metadata is removed by default.
- AVIF/HEIF need an engine with that codec: GD requires a build with libavif,
  Imagick requires libheif, pixelforge bundles it. A GD build without libavif
  throws `AVIF decoding is not supported by this GD build` unless a fallback
  engine is installed.
- `download()`/`response(['filename' => ...])` normalise the file extension to
  the encoded format, so `->toWebp()->download('export.png')` is served as
  `export.webp` (`Content-Type: image/webp`).
