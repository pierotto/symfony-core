<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;

#[CatchUpMissedRun]
final readonly class CaughtUpMessage
{
}
