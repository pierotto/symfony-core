<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class UnknownCurrencyException extends MoneyException
{
    public function __construct(string $currency, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('Unknown currency "%s".', $currency), previous: $previous);
    }
}
