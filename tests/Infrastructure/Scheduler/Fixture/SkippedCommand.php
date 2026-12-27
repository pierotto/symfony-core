<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsCommand('app:skipped')]
#[AsPeriodicTask('1 day', from: '2027-03-01 06:00 UTC')]
final readonly class SkippedCommand
{
    public function __construct(private RunRecorder $runRecorder)
    {
    }

    public function __invoke(): int
    {
        $this->runRecorder->runs[] = 'skipped command';

        return Command::SUCCESS;
    }
}
