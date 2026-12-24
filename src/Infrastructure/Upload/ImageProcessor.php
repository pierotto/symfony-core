<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Interfaces\ExceptionInterface;
use Intervention\Image\Interfaces\ImageInterface;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Exception\UploadException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * The only class that uses intervention/image besides the engines. None of its types or exceptions leaves the package.
 *
 * @internal
 */
final class ImageProcessor
{
    private const int SAMPLE_SIZE = 16;

    /** @var array<string, true> */
    private static array $supported = [];

    private readonly ImageEngineInterface $engine;

    /**
     * @param array<string, int> $quality by the value of the format
     */
    public function __construct(private readonly ImageDriver $imageDriver, private readonly array $quality)
    {
        $this->engine = $imageDriver->engine();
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
        if (!\extension_loaded($this->imageDriver->value)) {
            throw new ImageProcessingException(\sprintf('The PHP extension "%s" is not installed, processing images needs it.', $this->imageDriver->value));
        }

        foreach ($formats as $format) {
            $this->assertWorks('write', $format->mimeType(), fn () => $this->encode($this->canvas(), $format));
        }

        foreach (\array_intersect_key(ImageType::SAMPLES, \array_flip($mimeTypes)) as $mimeType => $path) {
            $this->assertWorks('read', $mimeType, fn () => $this->engine->read($path, $mimeType, [self::SAMPLE_SIZE, self::SAMPLE_SIZE]));
        }
    }

    /**
     * @throws UnreadableImageException
     * @throws TooManyPixelsException
     * @throws ImageProcessingException
     */
    public function open(string $path, string $mimeType, int $maxPixels): ImageInterface
    {
        $dimensions = ImageDimensions::read($path, $mimeType) ?? throw new UnreadableImageException();
        self::assertPixels($dimensions[0], $dimensions[1], $maxPixels);

        return $this->guarded(function () use ($path, $mimeType, $dimensions, $maxPixels): ImageInterface {
            $image = $this->engine->manager()->decode($this->engine->read($path, $mimeType, $dimensions));
            // The decoder has the last word, the header may lie.
            self::assertPixels($image->width(), $image->height(), $maxPixels);

            // ImageMagick has already turned HEIC and AVIF, in which the orientation is a part of the image.
            $isTurned = ImageDriver::Imagick === $this->imageDriver && \in_array($mimeType, ImageType::HEIF_CONTAINER, true);

            return self::upright($image, $isTurned ? 1 : ImageMetadata::orientation($path, $mimeType));
        });
    }

    public function resized(ImageInterface $image, int $width, int $height): ImageInterface
    {
        return $image->width() === $width && $image->height() === $height
            ? $image
            : $this->guarded(fn (): ImageInterface => $this->engine->resized($image, $width, $height));
    }

    /**
     * @throws ImageProcessingException
     */
    public function encode(ImageInterface $image, ImageFormat $format): string
    {
        $content = $this->guarded(fn (): string => $image->encode(match ($format) {
            ImageFormat::Jpeg => new JpegEncoder($this->quality[$format->value]),
            ImageFormat::Png => new PngEncoder(),
            ImageFormat::Webp => new WebpEncoder($this->quality[$format->value]),
            ImageFormat::Avif => new AvifEncoder($this->quality[$format->value]),
        })->toString());

        // GD only warns when it cannot encode.
        return '' !== $content ? $content : throw new ImageProcessingException(\sprintf('The image cannot be encoded as %s.', $format->value));
    }

    private function assertWorks(string $verb, string $mimeType, \Closure $try): void
    {
        $key = $this->imageDriver->value . ' ' . $verb . ' ' . $mimeType;
        if (isset(self::$supported[$key])) {
            return;
        }

        try {
            $try();
        } catch (UploadException $exception) {
            throw new ImageProcessingException(\sprintf('The driver "%s" cannot %s %s on this server.', $this->imageDriver->value, $verb, $mimeType), previous: $exception);
        }

        self::$supported[$key] = true;
    }

    private function canvas(): ImageInterface
    {
        return $this->guarded(fn (): ImageInterface => $this->engine->manager()->createImage(self::SAMPLE_SIZE, self::SAMPLE_SIZE));
    }

    private static function assertPixels(int $width, int $height, int $maxPixels): void
    {
        if ($width * $height > $maxPixels) {
            throw new TooManyPixelsException($width, $height, $maxPixels);
        }
    }

    private static function upright(ImageInterface $image, int $orientation): ImageInterface
    {
        return match ($orientation) {
            2 => $image->flip(),
            3 => $image->rotate(180),
            4 => $image->rotate(180)->flip(),
            5 => $image->rotate(90)->flip(),
            6 => $image->rotate(90),
            7 => $image->rotate(270)->flip(),
            8 => $image->rotate(270),
            default => $image,
        };
    }

    /**
     * @template T
     *
     * @param \Closure(): T $process
     *
     * @return T
     */
    private function guarded(\Closure $process): mixed
    {
        try {
            // An error handler could turn a warning of GD into an exception of its own.
            return @$process();
        } catch (ExceptionInterface|\ImagickException|\ImagickPixelException $exception) {
            $reason = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

            throw new ImageProcessingException('The image cannot be processed: ' . $reason);
        }
    }
}
