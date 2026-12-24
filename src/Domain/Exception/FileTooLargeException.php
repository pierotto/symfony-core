<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class FileTooLargeException extends RejectedFileException
{
    /**
     * @param int|null $maxBytes null when the limit is not known
     */
    public function __construct(public readonly ?int $maxBytes)
    {
        parent::__construct('The file is too large.');
    }
}
