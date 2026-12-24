<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class InvalidDecimalException extends MoneyException
{
    public function __construct(string $value, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('"%s" is not a decimal number.', $value), previous: $previous);
    }
}
