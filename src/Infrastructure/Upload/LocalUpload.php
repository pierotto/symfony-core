<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\EmptyFileException;
use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;
use Pierotto\SymfonyCore\Domain\Exception\UnsupportedFileTypeException;
use Pierotto\SymfonyCore\Domain\Exception\UploadStorageMissingException;
use Pierotto\SymfonyCore\Domain\Upload\AcceptedFile;
use Pierotto\SymfonyCore\Domain\Upload\StoredFile;
use Pierotto\SymfonyCore\Domain\Upload\UploadInterface;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Mime\MimeTypes;

final readonly class LocalUpload implements UploadInterface
{
    private const int MAX_ATTEMPTS = 10;

    private Filesystem $filesystem;
    private MimeTypes $mimeTypes;
    private ?PathTemplate $pathTemplate;
    private ?LocalDirectory $localDirectory;
    private ?ImageOriginals $imageOriginals;

    public function __construct(private UploadProfile $uploadProfile)
    {
        $this->filesystem = new Filesystem();
        $this->mimeTypes = new MimeTypes();
        $this->pathTemplate = null === $uploadProfile->path ? null : new PathTemplate($uploadProfile->path);
        $this->localDirectory = null === $uploadProfile->directory ? null : new LocalDirectory($uploadProfile->directory);
        $this->imageOriginals = null === $uploadProfile->image || null === $this->pathTemplate || null === $this->localDirectory
            ? null
            : new ImageOriginals($uploadProfile, $uploadProfile->image, $this->pathTemplate, $this->localDirectory);
    }

    public function accept(UploadSource $source): AcceptedFile
    {
        $temporaryFile = null === $source->base64 ? null : Base64Decoder::decode($source->base64, $this->uploadProfile->maxBytes);
        $path = $this->realPath(null === $temporaryFile ? (string) $source->path : \stream_get_meta_data($temporaryFile)['uri'] ?? '');
        $size = $this->checkedSize($path);
        $mimeType = $this->checkedMimeType($path);

        if (null !== $this->uploadProfile->maxPixels && \str_starts_with($mimeType, 'image/')) {
            $this->assertDimensions($path, $mimeType, $this->uploadProfile->maxPixels);
        }

        $this->imageOriginals?->assertSupported($mimeType);

        return new AcceptedFile($path, $mimeType, $this->mimeTypes->getExtensions($mimeType)[0], $size, $source->originalName, $temporaryFile);
    }

    public function store(AcceptedFile $file, array $values = []): StoredFile
    {
        if (null === $this->pathTemplate || null === $this->localDirectory) {
            throw new UploadStorageMissingException($this->uploadProfile->name);
        }

        $file = $this->imageOriginals?->process($file) ?? $file;

        for ($attempt = 1;; ++$attempt) {
            $path = $this->pathTemplate->render($file->originalName, $values);

            try {
                $this->imageOriginals?->assertFree($path . '.' . $file->extension);
                $this->localDirectory->create($path . '.' . $file->extension, $file->path, $file->size);
            } catch (FileAlreadyExistsException $exception) {
                if (!$this->pathTemplate->isRandom() || self::MAX_ATTEMPTS === $attempt) {
                    throw $exception;
                }

                continue;
            }

            return new StoredFile($path . '.' . $file->extension, $path, $file->extension, $file->mimeType, $file->size, $file->originalName);
        }
    }

    public function delete(string $path): void
    {
        if (null === $this->localDirectory) {
            throw new UploadStorageMissingException($this->uploadProfile->name);
        }

        $this->localDirectory->delete($path);
        $this->imageOriginals?->deleteVariants($path);
    }

    private function realPath(string $path): string
    {
        try {
            // A URL must not even be asked whether it exists.
            $realPath = Path::isLocal($path) ? $this->filesystem->readlink($path, canonicalize: true) : null;
        } catch (IOException $exception) {
            throw new FileStorageException('The path of the file to accept is not valid.', previous: $exception);
        }

        if (null === $realPath || !\is_file($realPath) || !\is_readable($realPath)) {
            throw new FileStorageException('The file to accept does not exist or cannot be read.');
        }

        return $realPath;
    }

    private function checkedSize(string $path): int
    {
        \clearstatcache(true, $path);
        $size = (int) \filesize($path);

        if (0 === $size) {
            throw new EmptyFileException();
        }

        if ($size > $this->uploadProfile->maxBytes) {
            throw new FileTooLargeException($this->uploadProfile->maxBytes);
        }

        return $size;
    }

    private function checkedMimeType(string $path): string
    {
        $mimeType = $this->mimeTypes->guessMimeType($path);

        if (null === $mimeType || !\in_array($mimeType, $this->uploadProfile->mimeTypes, true)) {
            throw new UnsupportedFileTypeException($mimeType);
        }

        return $mimeType;
    }

    private function assertDimensions(string $path, string $mimeType, int $maxPixels): void
    {
        [$width, $height] = ImageDimensions::read($path, $mimeType) ?? throw new UnreadableImageException();

        if ($width * $height > $maxPixels) {
            throw new TooManyPixelsException($width, $height, $maxPixels);
        }
    }
}
