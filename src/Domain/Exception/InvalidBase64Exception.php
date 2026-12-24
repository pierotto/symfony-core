<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class InvalidBase64Exception extends RejectedFileException
{
    public function __construct()
    {
        parent::__construct('The content is not valid base64.');
    }
}
