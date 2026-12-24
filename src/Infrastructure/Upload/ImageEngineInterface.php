<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;

/**
 * What intervention/image does not cover, or not the same way for both extensions.
 *
 * @internal
 */
interface ImageEngineInterface
{
    public function manager(): ImageManagerInterface;

    /**
     * Decodes the first frame with the decoder of the given type only, in sRGB and without metadata. Does not rotate it.
     *
     * @param array{int, int} $dimensions as in the header
     *
     * @throws UnreadableImageException
     * @throws ImageProcessingException
     */
    public function read(string $path, string $mimeType, array $dimensions): \Imagick|\GdImage;

    /**
     * Leaves the given image as it is.
     */
    public function resized(ImageInterface $image, int $width, int $height): ImageInterface;
}
