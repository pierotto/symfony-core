<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class UnsupportedFileTypeException extends RejectedFileException
{
    /**
     * @param string|null $mimeType the detected type, null when nothing was recognised
     */
    public function __construct(public readonly ?string $mimeType)
    {
        parent::__construct('This type of file is not allowed.');
    }
}
