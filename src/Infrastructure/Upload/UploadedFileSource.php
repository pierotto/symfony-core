<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Exception\EmptyFileException;
use Pierotto\SymfonyCore\Domain\Exception\FileStorageException;
use Pierotto\SymfonyCore\Domain\Exception\FileTooLargeException;
use Pierotto\SymfonyCore\Domain\Exception\IncompleteUploadException;
use Pierotto\SymfonyCore\Domain\Exception\UploadException;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class UploadedFileSource
{
    /**
     * @throws UploadException when PHP did not receive the file
     */
    public static function from(UploadedFile $file): UploadSource
    {
        return match ($file->getError()) {
            \UPLOAD_ERR_OK => UploadSource::path($file->getPathname(), $file->getClientOriginalName()),
            \UPLOAD_ERR_INI_SIZE => throw new FileTooLargeException((int) UploadedFile::getMaxFilesize()),
            \UPLOAD_ERR_FORM_SIZE => throw new FileTooLargeException(null),
            \UPLOAD_ERR_PARTIAL => throw new IncompleteUploadException(),
            \UPLOAD_ERR_NO_FILE => throw new EmptyFileException(),
            default => throw new FileStorageException($file->getErrorMessage()),
        };
    }
}
