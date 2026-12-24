<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class NotFiniteNumberException extends \InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The number must not be NaN or infinite.');
    }
}
