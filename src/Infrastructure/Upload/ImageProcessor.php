<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Exception\UploadException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * Turns, resizes and encodes images that {@see ImageDecoder} decoded.
 *
 * @internal
 */
final class ImageProcessor
{
    private const int SAMPLE_SIZE = 16;

    /** @var array<string, true> */
    private static array $supported = [];

    /**
     * @param array<string, int> $quality by the value of the format, a lossless one has none
     */
    public function __construct(private readonly array $quality)
    {
    }

    /**
     * An extension may be there without the codecs, so each one is tried. Only once in a process.
     *
     * @param list<string> $mimeTypes types to read
     * @param list<ImageFormat> $formats formats to write
     *
     * @throws ImageProcessingException
     */
    public function assertSupports(array $mimeTypes, array $formats): void
    {
        if (!\extension_loaded('imagick')) {
            throw new ImageProcessingException('The PHP extension "imagick" is not installed, processing images needs it.');
        }

        foreach ($formats as $format) {
            $this->assertWorks('write', $format->mimeType(), fn () => $this->encode(self::canvas(), $format));
        }

        foreach (\array_intersect_key(ImageResources::CODEC_CHECKS, \array_flip($mimeTypes)) as $mimeType => $path) {
            $this->assertWorks('read', $mimeType, static fn () => ImageDecoder::decode($path, $mimeType, [self::SAMPLE_SIZE, self::SAMPLE_SIZE]));
        }
    }

    /**
     * @throws UnreadableImageException
     * @throws TooManyPixelsException
     * @throws ImageProcessingException
     */
    public function open(string $path, string $mimeType, int $maxPixels): \Imagick
    {
        $dimensions = ImageDimensions::read($path, $mimeType) ?? throw new UnreadableImageException();
        self::assertPixels($dimensions[0], $dimensions[1], $maxPixels);

        $image = ImageDecoder::decode($path, $mimeType, $dimensions);
        // The decoder has the last word, the header may lie.
        self::assertPixels($image->getImageWidth(), $image->getImageHeight(), $maxPixels);

        return self::guarded(static fn (): \Imagick => self::upright($image, ExifOrientation::read($path, $mimeType)));
    }

    /**
     * Leaves the given image as it is.
     *
     * @throws ImageProcessingException
     */
    public function resized(\Imagick $image, int $width, int $height): \Imagick
    {
        if ($image->getImageWidth() === $width && $image->getImageHeight() === $height) {
            return $image;
        }

        return self::guarded(static function () use ($image, $width, $height): \Imagick {
            // Clones share the pixels until one of them changes.
            $resized = clone $image;
            $resized->scaleImage($width, $height);

            return $resized;
        });
    }

    /**
     * @throws ImageProcessingException
     */
    public function encode(\Imagick $image, ImageFormat $format): string
    {
        return self::guarded(function () use ($image, $format): string {
            $output = clone $image;

            if (ImageFormat::Jpeg === $format) {
                // A PNG may bring a background of its own.
                $output->setImageBackgroundColor('white');
                $output->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
            }

            $quality = $this->quality[$format->value] ?? null;
            if (null !== $quality) {
                // JPEG and WebP read the quality of the image, AVIF only the other one.
                $output->setImageCompressionQuality($quality);
                $output->setCompressionQuality($quality);
            }

            // Plain "png" would choose a palette or greys by the content.
            $output->setImageFormat(ImageFormat::Png === $format ? 'png32' : $format->value);

            return $output->getImageBlob();
        });
    }

    private function assertWorks(string $verb, string $mimeType, \Closure $try): void
    {
        $key = $verb . ' ' . $mimeType;
        if (isset(self::$supported[$key])) {
            return;
        }

        try {
            $try();
        } catch (UploadException $exception) {
            throw new ImageProcessingException(\sprintf('ImageMagick cannot %s %s on this server.', $verb, $mimeType), previous: $exception);
        }

        self::$supported[$key] = true;
    }

    private static function canvas(): \Imagick
    {
        return self::guarded(static function (): \Imagick {
            $image = new \Imagick();
            $image->newImage(self::SAMPLE_SIZE, self::SAMPLE_SIZE, 'white');

            return $image;
        });
    }

    private static function assertPixels(int $width, int $height, int $maxPixels): void
    {
        if ($width * $height > $maxPixels) {
            throw new TooManyPixelsException($width, $height, $maxPixels);
        }
    }

    private static function upright(\Imagick $image, int $orientation): \Imagick
    {
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 90,
            7, 8 => 270,
            default => 0,
        };

        if ($angle > 0) {
            $image->rotateImage('white', $angle);
        }

        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            $image->flopImage();
        }

        return $image;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $process
     *
     * @return T
     */
    private static function guarded(\Closure $process): mixed
    {
        try {
            return $process();
        } catch (\ImagickException $exception) {
            throw new ImageProcessingException('The image cannot be processed: ' . $exception->getMessage());
        }
    }
}
