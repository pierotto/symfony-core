<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class InvalidUtf8Exception extends \InvalidArgumentException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('The text is not valid UTF-8.', previous: $previous);
    }
}
