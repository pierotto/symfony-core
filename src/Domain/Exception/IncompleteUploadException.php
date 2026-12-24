<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class IncompleteUploadException extends RejectedFileException
{
    public function __construct()
    {
        parent::__construct('Only a part of the file arrived.');
    }
}
