<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Clock;

use Psr\Clock\ClockInterface as PsrClockInterface;

/**
 * Every value is a plain \DateTimeImmutable. Calculations keep the timezone of their input.
 * Seconds, minutes and hours are elapsed time, longer units move the date and keep the time of day.
 */
interface ClockInterface extends PsrClockInterface
{
    public function parse(string $datetime): \DateTimeImmutable;

    public function parseNullable(?string $datetime): ?\DateTimeImmutable;

    /**
     * Text without an offset is UTC, an offset in the text wins. The result is in the default timezone.
     */
    public function parseUtc(string $datetime): \DateTimeImmutable;

    /**
     * Midnight of a YYYY-MM-DD date in the default timezone.
     *
     * @throws \InvalidArgumentException when the text has another shape or the date does not exist
     */
    public function parseDate(string $date): \DateTimeImmutable;

    /**
     * Fields the format leaves out are zero, not the current time. A date that does not exist moves on
     * as in PHP, 30 February becomes 2 March. parseDate() refuses it.
     *
     * @throws \InvalidArgumentException when the value does not match the format
     */
    public function createFromFormat(string $format, string $value): \DateTimeImmutable;

    public function createFromTimestamp(int $timestamp): \DateTimeImmutable;

    public function createDate(int $year, int $month, int $day): \DateTimeImmutable;

    public function createDateTime(int $year, int $month, int $day, int $hour, int $minute): \DateTimeImmutable;

    /**
     * The same moment in another timezone.
     *
     * @throws \DateInvalidTimeZoneException when the timezone does not exist
     */
    public function toTimezone(\DateTimeImmutable $dateTime, string $timezone): \DateTimeImmutable;

    public function toUtc(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function toDefaultTimezone(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function today(): \DateTimeImmutable;

    public function yesterday(): \DateTimeImmutable;

    public function tomorrow(): \DateTimeImmutable;

    public function firstDayOfMonth(): \DateTimeImmutable;

    /**
     * The last microsecond of the current month.
     */
    public function lastDayOfMonth(): \DateTimeImmutable;

    public function addSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable;

    public function subSeconds(\DateTimeImmutable $dateTime, int $seconds): \DateTimeImmutable;

    public function addMinutes(\DateTimeImmutable $dateTime, int $minutes): \DateTimeImmutable;

    public function subMinutes(\DateTimeImmutable $dateTime, int $minutes): \DateTimeImmutable;

    public function addHours(\DateTimeImmutable $dateTime, int $hours): \DateTimeImmutable;

    public function subHours(\DateTimeImmutable $dateTime, int $hours): \DateTimeImmutable;

    public function addDays(\DateTimeImmutable $dateTime, int $days): \DateTimeImmutable;

    public function subDays(\DateTimeImmutable $dateTime, int $days): \DateTimeImmutable;

    /**
     * 31 January plus one month is 3 March (2 March in a leap year), as in PHP.
     */
    public function addMonths(\DateTimeImmutable $dateTime, int $months): \DateTimeImmutable;

    public function subMonths(\DateTimeImmutable $dateTime, int $months): \DateTimeImmutable;

    public function addYears(\DateTimeImmutable $dateTime, int $years): \DateTimeImmutable;

    public function subYears(\DateTimeImmutable $dateTime, int $years): \DateTimeImmutable;

    public function startOfDay(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function endOfDay(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function startOfMonth(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function endOfMonth(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function startOfYear(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function endOfYear(\DateTimeImmutable $dateTime): \DateTimeImmutable;

    public function isPast(\DateTimeImmutable $dateTime): bool;

    public function isFuture(\DateTimeImmutable $dateTime): bool;

    public function isToday(\DateTimeImmutable $dateTime): bool;

    public function isBefore(\DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    public function isAfter(\DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    public function isBeforeOrEqual(\DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    public function isAfterOrEqual(\DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    /**
     * Inclusive on both ends.
     */
    public function isBetween(\DateTimeImmutable $dateTime, \DateTimeImmutable $from, \DateTimeImmutable $to): bool;

    public function isSameAs(string $format, \DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    public function isSameDayOfWeek(\DateTimeImmutable $a, \DateTimeImmutable $b): bool;

    public function earliest(\DateTimeImmutable $a, \DateTimeImmutable $b): \DateTimeImmutable;

    public function latest(\DateTimeImmutable $a, \DateTimeImmutable $b): \DateTimeImmutable;

    /**
     * Whole days between the two, never negative.
     */
    public function diffInDays(\DateTimeImmutable $a, \DateTimeImmutable $b): int;

    /**
     * Signed: $b minus $a.
     */
    public function diffInMinutes(\DateTimeImmutable $a, \DateTimeImmutable $b): float;

    /**
     * Signed: $b minus $a.
     */
    public function diffInHours(\DateTimeImmutable $a, \DateTimeImmutable $b): float;

    /**
     * Which seven days of the month the date falls into, 1 to 5.
     */
    public function weekOfMonth(\DateTimeImmutable $dateTime): int;

    public function minutesOfDay(\DateTimeImmutable $dateTime): int;

    public function getDateInfo(\DateTimeImmutable $dateTime): DateInfo;

    public function toDateString(\DateTimeImmutable $dateTime): string;

    /**
     * Inclusive on both ends.
     *
     * @return list<\DateTimeImmutable>
     */
    public function datesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to, string $step = '1 day'): array;
}
