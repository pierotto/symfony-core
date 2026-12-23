<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Psr\Log\AbstractLogger;

/**
 * Keeps the timezone from the moment it is created, as Monolog does.
 */
final class TimezoneLogger extends AbstractLogger
{
    public readonly string $timezone;

    public function __construct()
    {
        $this->timezone = \date_default_timezone_get();
    }

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
    }
}
