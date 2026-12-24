<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class InvalidRangeException extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The lower bound must not be greater than the upper one and neither may be NaN.');
    }
}
