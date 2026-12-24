<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Upload\AcceptedFile;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Symfony\Component\Filesystem\Path;

/**
 * What an upload does differently for images.
 *
 * @internal
 */
final readonly class ImageOriginals
{
    private ImageProcessor $imageProcessor;
    private VariantPaths $variantPaths;
    private LocalDirectory $localDirectory;

    public function __construct(private UploadProfile $uploadProfile, private ImageProfile $imageProfile)
    {
        $this->imageProcessor = new ImageProcessor($imageProfile->driver, $imageProfile->quality);
        $this->variantPaths = new VariantPaths(new PathTemplate($uploadProfile->path), $imageProfile);
        $this->localDirectory = new LocalDirectory($uploadProfile->directory);
    }

    /**
     * Before the application writes anything about the file.
     */
    public function assertSupported(string $mimeType): void
    {
        $format = $this->imageProfile->storedFormat($mimeType);
        if (null !== $format && !$this->imageProfile->keepOriginal) {
            $this->imageProcessor->assertSupports([$mimeType], [$format]);
        }
    }

    public function process(AcceptedFile $file): AcceptedFile
    {
        $format = $this->imageProfile->storedFormat($file->mimeType);
        if (null === $format || $this->imageProfile->keepOriginal) {
            return $file;
        }

        $this->assertSupported($file->mimeType);
        $image = $this->imageProcessor->open($file->path, $file->mimeType, (int) $this->uploadProfile->maxPixels);
        [$width, $height] = VariantProfile::fit($image->width(), $image->height(), $this->imageProfile->maxWidth, $this->imageProfile->maxHeight);
        $content = $this->imageProcessor->encode($this->imageProcessor->resized($image, $width, $height), $format);

        return self::temporary($content, $format, $file->originalName);
    }

    /**
     * @throws FileAlreadyExistsException
     * @throws InvalidUploadPathException
     */
    public function assertFree(string $path): void
    {
        if (!self::isImage($path)) {
            return;
        }

        if ($this->variantPaths->isTakenByVariant($path)) {
            throw new InvalidUploadPathException(\sprintf('The path "%s" could belong to a variant of another image.', $path));
        }

        if ($this->existsAny($this->variantPaths->siblings($path)) || $this->existsAny($this->variantPaths->reserved($path))) {
            throw new FileAlreadyExistsException();
        }
    }

    /**
     * The original is already gone, so a worker that is making its variants right now deletes its last one itself.
     */
    public function deleteVariants(string $path): void
    {
        if (!self::isImage($path) || $this->existsAny($this->variantPaths->siblings($path))) {
            return;
        }

        $failure = null;
        foreach ($this->variantPaths->reserved($path) as $variant) {
            try {
                $this->localDirectory->delete($variant);
            } catch (FileStorageException $exception) {
                $failure ??= $exception;
            }
        }

        if (null !== $failure) {
            throw $failure;
        }
    }

    private static function isImage(string $path): bool
    {
        $extension = Path::getExtension($path);

        return \in_array($extension, ImageType::HEIF_EXTENSIONS, true)
            || \array_any(ImageFormat::cases(), static fn (ImageFormat $format): bool => $format->extension() === $extension);
    }

    /**
     * @param list<string> $paths
     */
    private function existsAny(array $paths): bool
    {
        return \array_any($paths, $this->localDirectory->exists(...));
    }

    private static function temporary(string $content, ImageFormat $format, ?string $originalName): AcceptedFile
    {
        $file = @\tmpfile();
        $size = \strlen($content);
        if (false === $file || $size !== @\fwrite($file, $content)) {
            throw new FileStorageException('The temporary file cannot be written.');
        }

        return new AcceptedFile(\stream_get_meta_data($file)['uri'] ?? '', $format->mimeType(), $format->extension(), $size, $originalName, $file);
    }
}
