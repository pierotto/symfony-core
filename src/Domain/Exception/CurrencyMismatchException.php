<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class CurrencyMismatchException extends MoneyException
{
    public function __construct(string $expected, string $actual)
    {
        parent::__construct(\sprintf('Expected an amount in %s, got %s.', $expected, $actual));
    }
}
