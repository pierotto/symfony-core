<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class UnreadableImageException extends RejectedFileException
{
    public function __construct()
    {
        parent::__construct('The dimensions of the image cannot be read.');
    }
}
