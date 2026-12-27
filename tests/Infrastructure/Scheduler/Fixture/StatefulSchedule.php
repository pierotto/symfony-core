<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Only a schedule that keeps its state catches up missed runs.
 */
final class StatefulSchedule implements ScheduleProviderInterface
{
    private ?Schedule $schedule = null;

    public function getSchedule(): Schedule
    {
        return $this->schedule ??= new Schedule()->stateful(new ArrayAdapter());
    }
}
