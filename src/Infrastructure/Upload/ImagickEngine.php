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
        try {
            $content = new Filesystem()->readFile($path);

            return self::withinLimits($dimensions, static function () use ($content, $mimeType): \Imagick {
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
            throw \in_array($exception->getCode(), self::SERVER_ERRORS, true)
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
     * The data may describe a larger image than the header did. The limits belong to the whole process, so they are
     * returned at once. Threads would return the limits of one another, so a thread-safe PHP keeps those of the server.
     *
     * @param array{int, int} $dimensions
     * @param \Closure(): \Imagick $read
     */
    private static function withinLimits(array $dimensions, \Closure $read): \Imagick
    {
        $wanted = [\Imagick::RESOURCETYPE_WIDTH => $dimensions[0], \Imagick::RESOURCETYPE_HEIGHT => $dimensions[1]];
        $previous = [];
        foreach ($wanted as $type => $dimension) {
            $previous[$type] = (int) \Imagick::getResourceLimit($type);
            if ($previous[$type] < $dimension) {
                throw new ImageProcessingException(\sprintf('ImageMagick on this server is limited to %d pixels in width or height.', $previous[$type]));
            }
        }

        if (\PHP_ZTS) {
            return $read();
        }

        // A photo may be turned while it is being decoded, and HEIC pads its data to whole blocks.
        $limit = (int) \ceil(\max($dimensions) / self::BLOCK_SIZE) * self::BLOCK_SIZE;

        try {
            foreach (\array_keys($wanted) as $type) {
                \Imagick::setResourceLimit($type, \min($limit, $previous[$type]));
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
