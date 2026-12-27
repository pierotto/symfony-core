<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Scheduler;

/**
 * Marks a command, a service or a message whose scheduled run is done however late it is. Only for
 * work that gives the same result at any time.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class CatchUpMissedRun
{
}
