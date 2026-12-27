<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', from: '2027-03-01 06:00 UTC')]
#[CatchUpMissedRun]
final readonly class CaughtUpService
{
    public function __construct(private RunRecorder $runRecorder)
    {
    }

    public function __invoke(): void
    {
        $this->runRecorder->runs[] = 'caught up service';
    }
}
