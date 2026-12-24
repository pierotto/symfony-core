<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class DivisionByZeroException extends MoneyException
{
    public function __construct()
    {
        parent::__construct('Division by zero.');
    }
}
