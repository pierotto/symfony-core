<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsCommand('app:caught-up', aliases: ['app:alias'], hidden: true)]
#[AsPeriodicTask('1 day', from: '2027-03-01 06:00 UTC', arguments: ['--force' => true])]
#[CatchUpMissedRun]
final readonly class CaughtUpCommand
{
    public function __construct(private RunRecorder $runRecorder)
    {
    }

    public function __invoke(#[Option] bool $force = false): int
    {
        $this->runRecorder->runs[] = $force ? 'caught up command' : 'caught up command without its option';

        return Command::SUCCESS;
    }
}
