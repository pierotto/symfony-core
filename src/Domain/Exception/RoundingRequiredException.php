<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class RoundingRequiredException extends MoneyException
{
    public function __construct(string $value, int $scale)
    {
        parent::__construct(\sprintf('%s does not fit into %d decimal places, a rounding mode is required.', $value, $scale));
    }
}
