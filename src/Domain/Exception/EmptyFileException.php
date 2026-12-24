<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class EmptyFileException extends RejectedFileException
{
    public function __construct()
    {
        parent::__construct('The file is missing or empty.');
    }
}
