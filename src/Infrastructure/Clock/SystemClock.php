<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Clock;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Clock\DateInfo;
use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\Clock\Clock as SymfonyClock;
use Symfony\Component\Clock\DatePoint;

/**
 * Tests freeze it with Symfony's ClockSensitiveTrait. A project may extend it with operations of its
 * own, everything that depends on the current time goes through now().
 */
class SystemClock implements ClockInterface
{
    public function __construct(
        private readonly PsrClockInterface $clock = new SymfonyClock(),
    ) {
    }

    public function now(): \DateTimeImmutable
    {
        return $this->toDefaultTimezone($this->clock->now());
    }

    public function parse(string $datetime): \DateTimeImmutable
    {
        return $this->plain(new DatePoint($datetime, reference: $this->now()));
    }

    public function parseNullable(?string $datetime): ?\DateTimeImmutable
    {
        return null === $datetime || '' === $datetime ? null : $this->parse($datetime);
    }

    public function parseUtc(string $datetime): \DateTimeImmutable
    {
        return $this->toDefaultTimezone(new DatePoint($datetime, new \DateTimeZone('UTC'), $this->now()));
    }

    public function parseDate(string $date): \DateTimeImmutable
    {
        if (1 !== \preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !\checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new \InvalidArgumentException(\sprintf('Value [%s] is not an existing date in the format YYYY-MM-DD.', $date));
        }

        return $this->createDate((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function createFromFormat(string $format, string $value): \DateTimeImmutable
    {
        $resetsMissingFields = \str_contains($format, '!') || \str_contains($format, '|');
        $date = \DateTimeImmutable::createFromFormat($resetsMissingFields ? $format : '!' . $format, $value);

        if (false === $date) {
            throw new \InvalidArgumentException(\sprintf('Value [%s] does not match format [%s].', $value, $format));
        }

        return $date;
    }

    public function createFromTimestamp(int $timestamp): \DateTimeImmutable
    {
        return $this->now()->setTimestamp($timestamp);
    }

    public function createDate(int $year, int $month, int $day): \DateTimeImmutable
    {
        return $this->startOfDay($this->now()->setDate($year, $month, $day));
    }

    public function createDateTime(int $year, int $month, int $day, int $hour, int $minute): \DateTimeImmutable
    {
        return $this->now()->setDate($year, $month, $day)->setTime($hour, $minute);
    }

    public function toTimezone(\DateTimeImmutable $dateTime, string $timezone): \DateTimeImmutable
    {
        return $this->plain($dateTime)->setTimezone(new \DateTimeZone($timezone));
    }

    public function toUtc(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->toTimezone($dateTime, 'UTC');
    }

    public function toDefaultTimezone(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->toTimezone($dateTime, \date_default_timezone_get());
    }

    public function today(): \DateTimeImmutable
    {
        return $this->startOfDay($this->now());
    }

    public function yesterday(): \DateTimeImmutable
    {
        return $this->subDays($this->today(), 1);
    }

    public function tomorrow(): \DateTimeImmutable
    {
        return $this->addDays($this->today(), 1);
    }

    public function firstDayOfMonth(): \DateTimeImmutable
    {
        return $this->startOfMonth($this->now());
    }

    public function lastDayOfMonth(): \DateTimeImmutable
    {
        return $this->endOfMonth($this->now());
    }

    public function addSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable
    {
        return $this->addElapsed($dateTime, $seconds, 'S');
    }

    public function subSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable
    {
        return $this->addSeconds($dateTime, -$seconds);
    }

    public function addMinutes(\DateTimeImmutable $dateTime, int $minutes): \DateTimeImmutable
    {
        return $this->addElapsed($dateTime, $minutes, 'M');
    }

    public function subMinutes(\DateTimeImmutable $dateTime, int $minutes): \DateTimeImmutable
    {
        return $this->addMinutes($dateTime, -$minutes);
    }

    public function addHours(\DateTimeImmutable $dateTime, int $hours): \DateTimeImmutable
    {
        return $this->addElapsed($dateTime, $hours, 'H');
    }

    public function subHours(\DateTimeImmutable $dateTime, int $hours): \DateTimeImmutable
    {
        return $this->addHours($dateTime, -$hours);
    }

    public function addDays(\DateTimeImmutable $dateTime, int $days): \DateTimeImmutable
    {
        return $dateTime->modify(\sprintf('%+d days', $days));
    }

    public function subDays(\DateTimeImmutable $dateTime, int $days): \DateTimeImmutable
    {
        return $this->addDays($dateTime, -$days);
    }

    public function addMonths(\DateTimeImmutable $dateTime, int $months): \DateTimeImmutable
    {
        return $dateTime->modify(\sprintf('%+d months', $months));
    }

    public function subMonths(\DateTimeImmutable $dateTime, int $months): \DateTimeImmutable
    {
        return $this->addMonths($dateTime, -$months);
    }

    public function addYears(\DateTimeImmutable $dateTime, int $years): \DateTimeImmutable
    {
        return $dateTime->modify(\sprintf('%+d years', $years));
    }

    public function subYears(\DateTimeImmutable $dateTime, int $years): \DateTimeImmutable
    {
        return $this->addYears($dateTime, -$years);
    }

    public function startOfDay(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $dateTime->setTime(0, 0);
    }

    public function endOfDay(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $dateTime->setTime(23, 59, 59, 999999);
    }

    public function startOfMonth(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->startOfDay($dateTime->modify('first day of this month'));
    }

    public function endOfMonth(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->endOfDay($dateTime->modify('last day of this month'));
    }

    public function startOfYear(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->startOfDay($dateTime->setDate((int) $dateTime->format('Y'), 1, 1));
    }

    public function endOfYear(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return $this->endOfDay($dateTime->setDate((int) $dateTime->format('Y'), 12, 31));
    }

    public function isPast(\DateTimeImmutable $dateTime): bool
    {
        return $dateTime < $this->now();
    }

    public function isFuture(\DateTimeImmutable $dateTime): bool
    {
        return $dateTime > $this->now();
    }

    public function isToday(\DateTimeImmutable $dateTime): bool
    {
        return $this->isSameAs('Y-m-d', $dateTime, $this->now());
    }

    public function isBefore(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a < $b;
    }

    public function isAfter(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a > $b;
    }

    public function isBeforeOrEqual(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a <= $b;
    }

    public function isAfterOrEqual(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a >= $b;
    }

    public function isBetween(\DateTimeImmutable $dateTime, \DateTimeImmutable $from, \DateTimeImmutable $to): bool
    {
        return $dateTime >= $from && $dateTime <= $to;
    }

    public function isSameAs(string $format, \DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $a->format($format) === $b->format($format);
    }

    public function isSameDayOfWeek(\DateTimeImmutable $a, \DateTimeImmutable $b): bool
    {
        return $this->isSameAs('N', $a, $b);
    }

    public function earliest(\DateTimeImmutable $a, \DateTimeImmutable $b): \DateTimeImmutable
    {
        return $a <= $b ? $a : $b;
    }

    public function latest(\DateTimeImmutable $a, \DateTimeImmutable $b): \DateTimeImmutable
    {
        return $a >= $b ? $a : $b;
    }

    public function diffInDays(\DateTimeImmutable $a, \DateTimeImmutable $b): int
    {
        return (int) $a->diff($b)->days;
    }

    public function diffInMinutes(\DateTimeImmutable $a, \DateTimeImmutable $b): float
    {
        return ($b->getTimestamp() - $a->getTimestamp()) / 60;
    }

    public function diffInHours(\DateTimeImmutable $a, \DateTimeImmutable $b): float
    {
        return ($b->getTimestamp() - $a->getTimestamp()) / 3600;
    }

    public function weekOfMonth(\DateTimeImmutable $dateTime): int
    {
        return (int) \ceil((int) $dateTime->format('j') / 7);
    }

    public function minutesOfDay(\DateTimeImmutable $dateTime): int
    {
        return (int) $dateTime->format('G') * 60 + (int) $dateTime->format('i');
    }

    public function getDateInfo(\DateTimeImmutable $dateTime): DateInfo
    {
        $dayOfWeek = (int) $dateTime->format('N');

        return new DateInfo(
            day: (int) $dateTime->format('j'),
            month: (int) $dateTime->format('n'),
            year: (int) $dateTime->format('Y'),
            daysInMonth: (int) $dateTime->format('t'),
            dayOfWeek: $dayOfWeek,
            isWeekend: $dayOfWeek >= 6,
        );
    }

    public function toDateString(\DateTimeImmutable $dateTime): string
    {
        return $dateTime->format('Y-m-d');
    }

    public function datesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, string $step = '1 day'): array
    {
        $dates = [];
        foreach (new \DatePeriod($from, \DateInterval::createFromDateString($step), $to, \DatePeriod::INCLUDE_END_DATE) as $date) {
            $dates[] = $date;
        }

        return $dates;
    }

    /**
     * modify() moves the clock face, which is an hour off when summer time starts or ends on the way.
     */
    private function addElapsed(\DateTimeImmutable $dateTime, int $amount, string $unit): \DateTimeImmutable
    {
        $interval = new \DateInterval(\sprintf('PT%d%s', \abs($amount), $unit));

        return $amount < 0 ? $dateTime->sub($interval) : $dateTime->add($interval);
    }

    /**
     * DatePoint is a subclass with an API of its own, which callers would start to depend on.
     */
    private function plain(\DateTimeImmutable $dateTime): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($dateTime);
    }
}
