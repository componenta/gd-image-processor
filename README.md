# GD Image Processor

The GD implementation of [componenta/image-processing](https://github.com/componenta/image-processing) for processing complete static raster image bytes. Crop, resize, conversion and encoding use one decode/encode pass. The package reads JPEG, PNG, WebP, AVIF and BMP; it writes JPEG, PNG, WebP and AVIF when the corresponding native codecs are available.

## Installation

`composer require componenta/gd-image-processor`

PHP 8.4 or newer, with GD and EXIF. The shared image-processing contract is installed transitively.

## Usage

```php
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Processing\ImageGeometryOptions;
use Componenta\Image\Processing\ImageProcessingOptions;
use Componenta\Image\Processing\ImageResize;

$processor = new GdProcessor();

$result = $processor->process($bytes, new ImageProcessingOptions(
    encoding: new GdEncodingOptions('image/webp', quality: 82),
    allowedSourceMimeTypes: ['image/jpeg', 'image/png'],
    geometry: new ImageGeometryOptions(resize: ImageResize::fit(1200, 1200)),
));
```

## API

### GdProcessor

Implements `Componenta\Image\Processing\ImageProcessorInterface`.

`supports(string $sourceMimeType, string $targetMimeType): bool` checks the runtime codec pair, including disabled native functions. Source MIME aliases are normalized; the target must be canonical. It does not inspect bytes or optional operations.

`process(string $raw, ImageProcessingOptions $options, ImageProcessingLimits $limits = new ImageProcessingLimits()): string` enforces the source allowlist and limits, validates input structure, applies orientation and requested geometry, encodes and validates the result. Returns complete image bytes. Unsupported format pairs, foreign encoding options and expected processing failures throw `Componenta\Image\Processing\Exception\ImageProcessingException`.

### GdEncodingOptions

The immutable encoding settings implement `ImageEncodingOptionsInterface`. A MIME string instead of an options object selects default GD settings.

| Argument | Meaning |
|---|---|
| targetMimeType | Canonical JPEG, PNG, WebP or AVIF MIME type |
| quality | Lossy quality 0–100; default JPEG 82, WebP/AVIF 80 |
| compressionLevel | PNG compression 0–9; default 6, PNG only |
| avifSpeed | null (native default) or 0–10; AVIF only |
| lossless | true selects WebP lossless; incompatible with lossy quality |
| jpegBackground | Optional RgbColor, default white; JPEG only |

Invalid arguments throw InvalidArgumentException. Common options, geometry, colors and limits are documented in [image-processing](https://github.com/componenta/image-processing). GD-specific classes are in `Componenta\Image\Gd`; internal classes are not part of the public API.

## Processing limitations

Source signature recognition and encoded dimensions are obtained from [componenta/image-metadata](https://github.com/componenta/image-metadata). The GD processor retains all codec-specific structural checks, source allowlist, resource limits and orientation handling. The shared reader's budget is set to the GD input byte limit so valid images with large headers are not limited to the standalone default.

Static images only. GD re-encodes pixels; metadata, ICC profiles, HDR and original bit depth are not guaranteed. PNG-to-PNG rejects 16-bit input; conversion of 16-bit PNG without a color key reduces precision; 16-bit color-key transparency is unsupported. GD can round alpha, including in lossless WebP. The native WebP encoder may also change RGB values under fully transparent pixels. Alpha preservation for 32-bit BMP is not guaranteed. Indexed Windows V4/V5 BMP with RGB or RLE4/RLE8 data is prepared using a compatible native header after structural validation; extended metadata and color profiles are not preserved. Top-down RLE BMP is rejected. Uncompressed BMP rows and palette indices are bounded before decoding. The exact legacy GD 8/24-bit BMP size-field discrepancy (both sizes omit row padding) is accepted only when all padded rows are physically present. RLE4/RLE8 BMP commands must fit their declared bounds, palette and raster and end with EOB; sparse RLE BMP is converted to RGB for PNG output to retain skipped background pixels. Geometry may convert indexed or color-key images to truecolor alpha. JPEG composites onto white or the selected background. Duplicate EXIF and ambiguous IFD0 orientation are rejected. Ambiguous primary AVIF spatial extents, repeated primary property associations, non-identity primary AVIF display transforms, ambiguous WebP alpha, and duplicate or misplaced PNG palette/transparency chunks or interrupted IDAT sequences are rejected.

Byte and geometry limits do not bound total native memory or time. Use independent process-level limits and isolation for untrusted files. For long-lived workers use a GD build with the [AVIF memory leak fix](https://github.com/libgd/libgd/pull/832), or isolate AVIF encoding in bounded-lifetime processes.

Internal classes are not public API. Files/streams and policies such as only-if-smaller belong to callers.

## Development

`composer check` runs Pest and PHPStan; `composer bench` runs PHPBench. CI targets PHP 8.4 and 8.5.

MIT license.
