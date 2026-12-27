<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Symfony\Component\Scheduler\Attribute\AsPeriodicTask;

#[AsPeriodicTask('1 day', from: '2027-03-01 06:00 UTC', schedule: 'relayed', transports: 'async')]
final class RelayedService
{
    public bool $isBroken = false;

    public function __construct(private readonly RunRecorder $runRecorder)
    {
    }

    public function __invoke(): void
    {
        if ($this->isBroken) {
            throw new \RuntimeException('Broken.');
        }

        $this->runRecorder->runs[] = 'relayed service';
    }
}
