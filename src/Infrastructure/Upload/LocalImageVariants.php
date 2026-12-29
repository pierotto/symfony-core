<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\ImageVariantsException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Exception\StoredFileNotFoundException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Exception\UploadException;
use Pierotto\SymfonyCore\Domain\Exception\UploadStorageMissingException;
use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;
use Pierotto\SymfonyCore\Domain\Upload\ImageVariant;
use Pierotto\SymfonyCore\Domain\Upload\ImageVariantsInterface;
use Pierotto\SymfonyCore\Domain\Upload\StoredImage;
use Symfony\Component\Mime\MimeTypes;

final readonly class LocalImageVariants implements ImageVariantsInterface
{
    private ImageProfile $imageProfile;
    private ImageProcessor $imageProcessor;
    private VariantPaths $variantPaths;
    private LocalDirectory $localDirectory;
    private MimeTypes $mimeTypes;

    public function __construct(private UploadProfile $uploadProfile)
    {
        $this->imageProfile = $uploadProfile->image ?? throw new \LogicException('The profile has no "image" section.');
        if (null === $uploadProfile->path || null === $uploadProfile->directory) {
            throw new UploadStorageMissingException($uploadProfile->name);
        }

        $this->imageProcessor = new ImageProcessor($this->imageProfile->quality);
        $this->variantPaths = new VariantPaths(new PathTemplate($uploadProfile->path), $this->imageProfile);
        $this->localDirectory = new LocalDirectory($uploadProfile->directory);
        $this->mimeTypes = new MimeTypes();
    }

    public function make(string $path, bool $overwrite = false): void
    {
        $original = $this->localDirectory->locate($path) ?? throw new StoredFileNotFoundException($path);
        $version = self::version($original);
        $mimeType = (string) $this->mimeTypes->guessMimeType($original);
        $format = ImageType::storedFormat($mimeType);
        if (null === $format) {
            return;
        }

        if ($this->variantPaths->isTakenByVariant($path)) {
            throw new InvalidUploadPathException(\sprintf('The path "%s" belongs to a variant, not to an original.', $path));
        }

        try {
            [$width, $height] = ImageDimensions::displayed($original, $mimeType) ?? throw new UnreadableImageException();
            $groups = $this->filesToMake($path, $format, $width, $height, $overwrite);
            if ([] === $groups) {
                return;
            }

            $this->imageProcessor->assertSupports([$mimeType], []);
            $image = $this->imageProcessor->open($original, $mimeType, (int) $this->uploadProfile->maxPixels);
        } catch (UploadException $exception) {
            // A file that is being deleted looks like a damaged one.
            throw $version === self::version($original) ? $exception : new StoredFileNotFoundException($path);
        }

        $failures = [];
        foreach ($groups as [$dimensions, $files]) {
            $failures += $this->makeFiles($image, $dimensions, $files, $original, $version, $path);
        }

        if ([] !== $failures) {
            throw new ImageVariantsException($failures);
        }
    }

    public function find(string $path): ?StoredImage
    {
        $original = $this->localDirectory->locate($path);
        $mimeType = null === $original ? null : $this->mimeTypes->guessMimeType($original);
        $format = null === $mimeType ? null : ImageType::storedFormat($mimeType);
        $dimensions = null === $original || null === $mimeType || null === $format ? null : ImageDimensions::displayed($original, $mimeType);
        if (null === $format || null === $dimensions) {
            return null;
        }

        $variants = [];
        foreach ($this->variantPaths->files($path, $format) as $file) {
            $variantPath = $this->localDirectory->locate($file->path);
            $variantDimensions = null === $variantPath ? null : ImageDimensions::displayed($variantPath, $file->format->mimeType());
            if (null !== $variantDimensions) {
                $variants[] = new ImageVariant($file->variant->name, $file->scale, $file->format, $file->path, ...$variantDimensions);
            }
        }

        return new StoredImage($path, $dimensions[0], $dimensions[1], $variants);
    }

    /**
     * Files of the same dimensions share the resized image.
     *
     * @return array<string, array{array{int, int}, non-empty-list<VariantFile>}>
     */
    private function filesToMake(string $path, ImageFormat $format, int $width, int $height, bool $overwrite): array
    {
        $groups = [];
        foreach ($this->variantPaths->files($path, $format) as $file) {
            $dimensions = $file->variant->dimensions($width, $height, $file->scale);
            $isSkipped = null === $dimensions || ($this->imageProfile->skipFullSize && [$width, $height] === $dimensions);
            if ($isSkipped || (!$overwrite && $this->localDirectory->exists($file->path))) {
                continue;
            }

            $key = \implode('x', $dimensions);
            $groups[$key] = [$dimensions, [...$groups[$key][1] ?? [], $file]];
        }

        return $groups;
    }

    /**
     * @param array{int, int} $dimensions
     * @param list<VariantFile> $files
     *
     * @return array<string, UploadException> failures by the path of the variant
     */
    private function makeFiles(\Imagick $image, array $dimensions, array $files, string $original, string $version, string $path): array
    {
        try {
            $resized = $this->imageProcessor->resized($image, ...$dimensions);
        } catch (ImageProcessingException $exception) {
            return \array_fill_keys(\array_map(static fn (VariantFile $file): string => $file->path, $files), $exception);
        }

        $failures = [];
        foreach ($files as $file) {
            try {
                $this->imageProcessor->assertSupports([], [$file->format]);
                $this->localDirectory->write($file->path, $this->imageProcessor->encode($resized, $file->format));
            } catch (UploadException $exception) {
                $failures[$file->path] = $exception;

                continue;
            }

            // Deleted or replaced in the meantime. Nobody else would clean the file, or it would pass for a new one.
            if ($version !== self::version($original)) {
                $this->localDirectory->delete($file->path);

                throw new StoredFileNotFoundException($path);
            }
        }

        return $failures;
    }

    private static function version(string $file): string
    {
        \clearstatcache(true, $file);
        $stat = @\stat($file);

        return false === $stat ? '' : \implode(' ', [$stat['ino'], $stat['size'], $stat['mtime']]);
    }
}
