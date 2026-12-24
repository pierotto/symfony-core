<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class NumberOutOfRangeException extends MoneyException
{
    public function __construct(string $value, string $type, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('%s is out of range of %s.', $value, $type), previous: $previous);
    }
}
