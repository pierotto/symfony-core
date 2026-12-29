<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidUploadPathException;
use Pierotto\SymfonyCore\Domain\Exception\RejectedFileException;
use Pierotto\SymfonyCore\Domain\Exception\UploadStorageMissingException;

interface UploadInterface
{
    /**
     * @throws RejectedFileException
     * @throws FileStorageException
     */
    public function accept(UploadSource $source): AcceptedFile;

    /**
     * @param array<string, int|string> $values values of the application's own placeholders in the path
     *
     * @throws FileAlreadyExistsException
     * @throws RejectedFileException when an image that is processed cannot be decoded
     * @throws InvalidUploadPathException
     * @throws FileStorageException
     * @throws UploadStorageMissingException when the profile only accepts files
     */
    public function store(AcceptedFile $file, array $values = []): StoredFile;

    /**
     * A file that no longer exists is not an error.
     *
     * @param string $path relative to the directory of the profile, with the extension
     *
     * @throws InvalidUploadPathException
     * @throws FileStorageException
     * @throws UploadStorageMissingException when the profile only accepts files
     */
    public function delete(string $path): void;
}
