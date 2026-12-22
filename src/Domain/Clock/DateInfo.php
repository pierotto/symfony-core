<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Clock;

readonly class DateInfo
{
    public function __construct(
        public int $day,
        public int $month,
        public int $year,
        public int $daysInMonth,
        public int $dayOfWeek,
        public bool $isWeekend,
    ) {
    }
}
