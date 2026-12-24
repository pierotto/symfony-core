<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class InvalidScaleException extends MoneyException
{
    public function __construct(int $scale)
    {
        parent::__construct(\sprintf('The number of decimal places must not be negative, %d given.', $scale));
    }
}
