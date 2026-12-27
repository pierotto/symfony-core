<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Symfony\Component\Console\Command\Command;

/**
 * Has its name only in the tag of the service.
 */
#[CatchUpMissedRun]
final class TaggedCommand
{
    public function __invoke(): int
    {
        return Command::SUCCESS;
    }
}
