<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class FileAlreadyExistsException extends UploadException
{
    public function __construct()
    {
        parent::__construct('Another file is already stored at this path.');
    }
}
