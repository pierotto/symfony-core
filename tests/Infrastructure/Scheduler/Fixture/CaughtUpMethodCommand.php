<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsCommand('app:group', hidden: true)]
#[CatchUpMissedRun]
final readonly class CaughtUpMethodCommand
{
    public function __construct(private RunRecorder $runRecorder)
    {
    }

    #[AsCommand('prune')]
    #[AsPeriodicTask('1 day', from: '2027-03-01 06:00 UTC')]
    public function prune(): int
    {
        $this->runRecorder->runs[] = 'caught up method command';

        return Command::SUCCESS;
    }
}
