<?php

declare(strict_types=1);

use Componenta\Image\Processing\Exception\ImageProcessingException;
use Componenta\Image\Gd\GdProcessor;
use Componenta\Image\Gd\GdEncodingOptions;
use Componenta\Image\Processing\ImageProcessingOptions;

// Two independently encoded AV1 image items, with a thmb reference 2 -> 1.
// libavif 1.2.1 decodes the primary item as 32x16. Only the associated irot
// property differs between fixtures; the actual AV1 samples are unchanged.
test('AVIF display checks apply to the primary image, not its unused thumbnail', function (string $fixture, bool $rotatedPrimary): void {
    if (!(new GdProcessor())->supports('image/avif', 'image/png')) {
        $this->markTestSkipped('AVIF decoding unavailable.');
    }
    $source = base64_decode($fixture, true);
    $info = getimagesizefromstring($source);
    expect($info['mime'])->toBe('image/avif');
    expect([$info[0], $info[1]])->toBe([32, 16]);
    $native = imagecreatefromstring($source);
    expect($native)->toBeInstanceOf(GdImage::class);
    expect([imagesx($native), imagesy($native)])->toBe([32, 16]);
    if ($rotatedPrimary) {
        expect(fn() => (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/avif'])))
            ->toThrow(ImageProcessingException::class, 'AVIF display transformation');

        return;
    }
    $result = (new GdProcessor())->process($source, new ImageProcessingOptions(new GdEncodingOptions('image/png', compressionLevel: 6), ['image/avif']));
    $output = imagecreatefromstring($result);
    expect($output)->toBeInstanceOf(GdImage::class);
    expect([imagesx($output), imagesy($output)])->toBe([32, 16]);
})->with([
    'rotated thumbnail' => ['AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAAGBbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAACxpbG9jAAAAAEQAAAIAAQAAAAEAAAGpAAAAKgACAAAAAQAAAdMAAAAsAAAAQmlpbmYAAAAAAAIAAAAaaW5mZQIAAAAAAQAAYXYwMUNvbG9yAAAAABppbmZlAgAAAAACAABhdjAxQ29sb3IAAAAAGmlyZWYAAAAAAAAADnRobWIAAgABAAEAAAC+aXBycAAAAJdpcGNvAAAAFGlzcGUAAAAAAAAAIAAAABAAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAABRpc3BlAAAAAAAAABAAAAAIAAAAEHBpeGkAAAAAAwgICAAAAAxhdjFDgQAMAAAAABNjb2xybmNseAABAA0ABoAAAAAJaXJvdAEAAAAfaXBtYQAAAAAAAAACAAEEAQKDBAACBQUGhwiJAAAAXm1kYXQSAAoJGBD/7RAQ0GhAMhsTB7e2aQEEEF4QAAAAV9suKREhBt+xs7LWEUASAAoIGAy/tEBDQaEyHhMHt7ZpAQQQXhAAAADLqenr2WFMP9+C48wRZeU+8A==', false],
    'rotated primary' => ['AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAAGBbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAOcGl0bQAAAAAAAQAAACxpbG9jAAAAAEQAAAIAAQAAAAEAAAGpAAAAKgACAAAAAQAAAdMAAAAsAAAAQmlpbmYAAAAAAAIAAAAaaW5mZQIAAAAAAQAAYXYwMUNvbG9yAAAAABppbmZlAgAAAAACAABhdjAxQ29sb3IAAAAAGmlyZWYAAAAAAAAADnRobWIAAgABAAEAAAC+aXBycAAAAJdpcGNvAAAAFGlzcGUAAAAAAAAAIAAAABAAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAABRpc3BlAAAAAAAAABAAAAAIAAAAEHBpeGkAAAAAAwgICAAAAAxhdjFDgQAMAAAAABNjb2xybmNseAABAA0ABoAAAAAJaXJvdAEAAAAfaXBtYQAAAAAAAAACAAEFAQKDBIkAAgQFBocIAAAAXm1kYXQSAAoJGBD/7RAQ0GhAMhsTB7e2aQEEEF4QAAAAV9suKREhBt+xs7LWEUASAAoIGAy/tEBDQaEyHhMHt7ZpAQQQXhAAAADLqenr2WFMP9+C48wRZeU+8A==', true],
    '32-bit primary ID with rotated thumbnail' => ['AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAAGDbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAQcGl0bQEAAAAAAAABAAAALGlsb2MAAAAARAAAAgABAAAAAQAAAasAAAAqAAIAAAABAAAB1QAAACwAAABCaWluZgAAAAAAAgAAABppbmZlAgAAAAABAABhdjAxQ29sb3IAAAAAGmluZmUCAAAAAAIAAGF2MDFDb2xvcgAAAAAaaXJlZgAAAAAAAAAOdGhtYgACAAEAAQAAAL5pcHJwAAAAl2lwY28AAAAUaXNwZQAAAAAAAAAgAAAAEAAAABBwaXhpAAAAAAMICAgAAAAMYXYxQ4EADAAAAAATY29scm5jbHgAAQANAAaAAAAAFGlzcGUAAAAAAAAAEAAAAAgAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAAAlpcm90AQAAAB9pcG1hAAAAAAAAAAIAAQQBAoMEAAIFBQaHCIkAAABebWRhdBIACgkYEP/tEBDQaEAyGxMHt7ZpAQQQXhAAAABX2y4pESEG37GzstYRQBIACggYDL+0QENBoTIeEwe3tmkBBBBeEAAAAMup6evZYUw/34LjzBFl5T7w', false],
    '32-bit primary ID with rotated primary' => ['AAAAIGZ0eXBhdmlmAAAAAGF2aWZtaWYxbWlhZk1BMUIAAAGDbWV0YQAAAAAAAAAhaGRscgAAAAAAAAAAcGljdAAAAAAAAAAAAAAAAAAAAAAQcGl0bQEAAAAAAAABAAAALGlsb2MAAAAARAAAAgABAAAAAQAAAasAAAAqAAIAAAABAAAB1QAAACwAAABCaWluZgAAAAAAAgAAABppbmZlAgAAAAABAABhdjAxQ29sb3IAAAAAGmluZmUCAAAAAAIAAGF2MDFDb2xvcgAAAAAaaXJlZgAAAAAAAAAOdGhtYgACAAEAAQAAAL5pcHJwAAAAl2lwY28AAAAUaXNwZQAAAAAAAAAgAAAAEAAAABBwaXhpAAAAAAMICAgAAAAMYXYxQ4EADAAAAAATY29scm5jbHgAAQANAAaAAAAAFGlzcGUAAAAAAAAAEAAAAAgAAAAQcGl4aQAAAAADCAgIAAAADGF2MUOBAAwAAAAAE2NvbHJuY2x4AAEADQAGgAAAAAlpcm90AQAAAB9pcG1hAAAAAAAAAAIAAQUBAoMEiQACBAUGhwgAAABebWRhdBIACgkYEP/tEBDQaEAyGxMHt7ZpAQQQXhAAAABX2y4pESEG37GzstYRQBIACggYDL+0QENBoTIeEwe3tmkBBBBeEAAAAMup6evZYUw/34LjzBFl5T7w', true],
]);
