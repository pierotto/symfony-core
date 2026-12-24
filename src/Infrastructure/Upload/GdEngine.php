<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * @internal
 */
final class GdEngine implements ImageEngineInterface
{
    /**
     * Four for each pixel, twice: turning an image and adding a background need a copy.
     */
    private const int BYTES_PER_PIXEL = 8;

    public function manager(): ImageManagerInterface
    {
        return ImageManager::usingDriver(Driver::class, autoOrientation: false, decodeAnimation: false);
    }

    public function read(string $path, string $mimeType, array $dimensions): \GdImage
    {
        self::assertMemory($dimensions[0] * $dimensions[1] * self::BYTES_PER_PIXEL);

        \error_clear_last();
        $image = match (ImageFormat::tryFromMimeType($mimeType)) {
            ImageFormat::Jpeg => @\imagecreatefromjpeg($path),
            ImageFormat::Png => @\imagecreatefrompng($path),
            ImageFormat::Webp => @\imagecreatefromwebp($path),
            ImageFormat::Avif => @\imagecreatefromavif($path),
            null => throw new ImageProcessingException(\sprintf('GD cannot read %s.', $mimeType)),
        };

        if (false === $image) {
            throw new UnreadableImageException(\error_get_last()['message'] ?? 'GD gave no reason.');
        }

        \imagepalettetotruecolor($image);
        \imagealphablending($image, false);
        \imagesavealpha($image, true);

        $profile = ImageMetadata::colorProfile($path, $mimeType);
        if (null !== $profile) {
            GdColorConverter::toSrgb($image, $profile);
        }

        return $image;
    }

    public function resized(ImageInterface $image, int $width, int $height): ImageInterface
    {
        $source = $image->core()->native();
        \assert($source instanceof \GdImage);

        // Resizing by the library changes the image itself, and its clone would copy all the pixels.
        $target = \imagecreatetruecolor(\max(1, $width), \max(1, $height));
        if (false === $target) {
            throw new ImageProcessingException('GD cannot create an image.');
        }

        \imagealphablending($target, false);
        \imagesavealpha($target, true);
        \imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, \imagesx($source), \imagesy($source));

        return $this->manager()->decode($target);
    }

    /**
     * Running out of memory is a fatal error, a queue would start with the same image again and again.
     */
    private static function assertMemory(int $bytes): void
    {
        $limit = \ini_parse_quantity((string) \ini_get('memory_limit'));

        if ($limit > 0 && $bytes > $limit - \memory_get_usage()) {
            throw new ImageProcessingException(\sprintf('GD needs about %d MB of memory for the image, which is over memory_limit.', \intdiv($bytes, 1024 ** 2)));
        }
    }
}
