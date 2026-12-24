<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\ImageProcessingException;
use Pierotto\SymfonyCore\Domain\Exception\ImageVariantsException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Exception\StoredFileNotFoundException;
use Pierotto\SymfonyCore\Domain\Exception\TooManyPixelsException;
use Pierotto\SymfonyCore\Domain\Exception\UnreadableImageException;

interface ImageVariantsInterface
{
    /**
     * Makes the variants of a stored original. A file that is not an image has none, which is not an error.
     *
     * @param string $path path of the original, as in {@see StoredFile::$path}
     * @param bool $overwrite make the existing ones again too
     *
     * @throws StoredFileNotFoundException when the original does not exist, or was deleted or replaced meanwhile
     * @throws UnreadableImageException
     * @throws TooManyPixelsException
     * @throws ImageProcessingException when the server cannot process images
     * @throws ImageVariantsException when some variants failed, the others are finished
     * @throws InvalidUploadPathException
     * @throws FileStorageException
     */
    public function make(string $path, bool $overwrite = false): void;

    /**
     * Reads the headers of the files, so cache the result where it is needed often.
     *
     * @param string $path path of the original, as in {@see StoredFile::$path}
     *
     * @throws InvalidUploadPathException
     * @throws FileStorageException
     *
     * @return StoredImage|null null when the file does not exist or is not a readable image
     */
    public function find(string $path): ?StoredImage;
}
