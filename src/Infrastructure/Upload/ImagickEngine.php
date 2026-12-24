<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @internal
 */
final class ImagickEngine implements ImageEngineInterface
{
    private const string SRGB_PROFILE = __DIR__ . '/Resources/srgb.icc';
    private const int COLOR_BITS = 8;
    private const int BLOCK_SIZE = 64;

    /**
     * Phones use tiles of 512 pixels, the last ones in a row and in a column reach out of the photo.
     */
    private const int HEIF_TILE_SIZE = 1024;

    private const string HEIF_LIMIT_ERROR = 'Security limit exceeded';

    /**
     * ResourceLimitError, DelegateError, MissingDelegateError, CacheError, ConfigureError and PolicyError of ImageMagick.
     */
    private const array SERVER_ERRORS = [400, 415, 420, 445, 495, 499];

    public function manager(): ImageManagerInterface
    {
        // The orientation is applied by ImageProcessor, ImageMagick knows it only for some formats.
        return ImageManager::usingDriver(Driver::class, autoOrientation: false, decodeAnimation: false, strip: true);
    }

    public function read(string $path, string $mimeType, array $dimensions): \Imagick
    {
        $limit = self::sideLimit($path, $mimeType, $dimensions);
        $serverLimit = \min(self::serverLimits());

        try {
            $content = new Filesystem()->readFile($path);

            return self::withinLimit($limit, $dimensions, static function () use ($content, $mimeType): \Imagick {
                $imagick = new \Imagick();
                // The prefix forces the coder, otherwise the content could pick another one, such as SVG or MVG.
                $imagick->setFilename((ImageFormat::tryFromMimeType($mimeType)->name ?? 'Heic') . ':image[0]');
                $imagick->readImageBlob($content);
                self::convertToSrgb($imagick);
                $imagick->setImageDepth(self::COLOR_BITS);
                $imagick->stripImage();
                $imagick->setImagePage(0, 0, 0, 0);

                return $imagick;
            });
        } catch (IOException) {
            throw new ImageProcessingException('The image no longer exists or cannot be read.');
        } catch (\ImagickException $exception) {
            // libheif reports its limit as a damaged file. It is one, unless the server allows less than the image needs.
            $isServerLimit = $serverLimit < $limit && \str_contains($exception->getMessage(), self::HEIF_LIMIT_ERROR);

            throw $isServerLimit || \in_array($exception->getCode(), self::SERVER_ERRORS, true)
                ? new ImageProcessingException('ImageMagick cannot process the image: ' . $exception->getMessage())
                : new UnreadableImageException($exception->getMessage());
        }
    }

    public function resized(ImageInterface $image, int $width, int $height): ImageInterface
    {
        // Clones share the pixels until one of them changes.
        return (clone $image)->resize($width, $height);
    }

    /**
     * The longest side the decoder may meet. A photo may be turned while it is being decoded.
     *
     * ImageMagick gives the square of it to libheif, which refuses to decode more than twice as many pixels in total.
     * The whole photo and all its tiles count into that, and once more for transparency.
     *
     * @param array{int, int} $dimensions
     */
    private static function sideLimit(string $path, string $mimeType, array $dimensions): int
    {
        if (!\in_array($mimeType, ImageType::HEIF_CONTAINER, true)) {
            return (int) \ceil(\max($dimensions) / self::BLOCK_SIZE) * self::BLOCK_SIZE;
        }

        $pixels = 2 * ($dimensions[0] + self::HEIF_TILE_SIZE) * ($dimensions[1] + self::HEIF_TILE_SIZE);

        return \max(HeifProperties::longestSide($path) + self::HEIF_TILE_SIZE, (int) \ceil(\sqrt($pixels)));
    }

    /**
     * @return non-empty-array<int, int> by the type of the resource
     */
    private static function serverLimits(): array
    {
        return [
            \Imagick::RESOURCETYPE_WIDTH => (int) \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_WIDTH),
            \Imagick::RESOURCETYPE_HEIGHT => (int) \Imagick::getResourceLimit(\Imagick::RESOURCETYPE_HEIGHT),
        ];
    }

    /**
     * The data may describe a larger image than the header did. The limits belong to the whole process, so they are
     * returned at once. Threads would return the limits of one another, so a thread-safe PHP keeps those of the server.
     *
     * @param array{int, int} $dimensions
     * @param \Closure(): \Imagick $read
     */
    private static function withinLimit(int $limit, array $dimensions, \Closure $read): \Imagick
    {
        $previous = self::serverLimits();
        foreach ([\Imagick::RESOURCETYPE_WIDTH => $dimensions[0], \Imagick::RESOURCETYPE_HEIGHT => $dimensions[1]] as $type => $dimension) {
            if ($previous[$type] < $dimension) {
                throw new ImageProcessingException(\sprintf('ImageMagick on this server is limited to %d pixels in width or height.', $previous[$type]));
            }
        }

        if (\PHP_ZTS) {
            return $read();
        }

        try {
            foreach ($previous as $type => $previousLimit) {
                \Imagick::setResourceLimit($type, \min($limit, $previousLimit));
            }

            return $read();
        } finally {
            foreach ($previous as $type => $previousLimit) {
                \Imagick::setResourceLimit($type, $previousLimit);
            }
        }
    }

    private static function convertToSrgb(\Imagick $imagick): void
    {
        if ([] !== $imagick->getImageProfiles('icc', false)) {
            try {
                $imagick->profileImage('icc', new Filesystem()->readFile(self::SRGB_PROFILE));
            } catch (\ImagickException) {
                // A damaged profile says nothing about the colours, browsers ignore it too.
                $imagick->removeImageProfile('icc');
            }
        }

        if (\Imagick::COLORSPACE_SRGB !== $imagick->getImageColorspace()) {
            $imagick->transformImageColorspace(\Imagick::COLORSPACE_SRGB);
        }
    }
}
