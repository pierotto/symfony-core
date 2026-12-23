<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Clock;

use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Clock\DateInfo;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class SystemClockTest extends TestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2027-03-10 14:25:36.123456';

    private string $originalTimezone;

    #[Before]
    protected function rememberTimezone(): void
    {
        $this->originalTimezone = \date_default_timezone_get();
    }

    #[After]
    protected function restoreTimezone(): void
    {
        \date_default_timezone_set($this->originalTimezone);
    }

    #[Before]
    protected function freezeCarbon(): void
    {
        CarbonImmutable::setTestNow(self::NOW);
    }

    #[After]
    protected function unfreezeCarbon(): void
    {
        CarbonImmutable::setTestNow();
    }

    public function testNowIsPlainAndInTheDefaultTimezone(): void
    {
        $now = (new SystemClock(new MockClock('2027-03-10 12:00:00 UTC')))->now();

        self::assertSame(\DateTimeImmutable::class, $now::class);
        self::assertSame('2027-03-10 13:00:00 Europe/Prague', $now->format('Y-m-d H:i:s e'));
    }

    public function testSymfonyTraitFreezesTheDefaultClock(): void
    {
        self::mockTime('2027-01-01 08:00');

        self::assertSame('2027-01-01 08:00', (new SystemClock())->now()->format('Y-m-d H:i'));
    }

    #[DataProvider('texts')]
    public function testParsesTheSameAsCarbon(string $text): void
    {
        $this->assertSameMoment(CarbonImmutable::parse($text), $this->clock()->parse($text));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function texts(): iterable
    {
        yield ['2027-05-01'];
        yield ['2027-05-01 10:20:30'];
        yield ['2027-05-01T10:20:30+05:00'];
        yield ['2027-05-01T10:20:30Z'];
        yield ['now'];
        yield ['today'];
        yield ['+1 day'];
        yield ['tomorrow 08:00'];
        yield ['first day of next month midnight'];
        yield ['12:00'];
        yield ['@1800000000'];
    }

    public function testParsesNothingAsNull(): void
    {
        self::assertNull($this->clock()->parseNullable(null));
        self::assertNull($this->clock()->parseNullable(''));
        self::assertSame('2027-05-01', $this->clock()->parseNullable('2027-05-01')?->format('Y-m-d'));
    }

    public function testMovesTheDateTheSameAsCarbon(): void
    {
        // Ends of months, a leap day, midnight and both changes of summer time.
        $dates = ['2027-01-31 10:00', '2028-02-29 00:00', '2027-12-31 23:59:59', '2027-03-28 01:30', '2027-03-27 02:30', '2027-10-31 01:30', '2027-10-31 02:30', '2027-10-30 02:30', '2027-06-15 12:00 UTC'];
        $clock = $this->clock();

        foreach ($dates as $text) {
            $date = new \DateTimeImmutable($text);
            $carbon = CarbonImmutable::instance($date);

            foreach ([-13, -1, 0, 1, 2, 24, 90] as $amount) {
                $this->assertSameMoment($carbon->addSeconds($amount), $clock->addSeconds($date, $amount));
                $this->assertSameMoment($carbon->addMinutes($amount), $clock->addMinutes($date, $amount));
                $this->assertSameMoment($carbon->subMinutes($amount), $clock->subMinutes($date, $amount));
                $this->assertSameMoment($carbon->addHours($amount), $clock->addHours($date, $amount));
                $this->assertSameMoment($carbon->subHours($amount), $clock->subHours($date, $amount));
                $this->assertSameMoment($carbon->addDays($amount), $clock->addDays($date, $amount));
                $this->assertSameMoment($carbon->subDays($amount), $clock->subDays($date, $amount));
                $this->assertSameMoment($carbon->addMonths($amount), $clock->addMonths($date, $amount));
                $this->assertSameMoment($carbon->subMonths($amount), $clock->subMonths($date, $amount));
                $this->assertSameMoment($carbon->addYears($amount), $clock->addYears($date, $amount));
                $this->assertSameMoment($carbon->subYears($amount), $clock->subYears($date, $amount));
            }

            $this->assertSameMoment($carbon->startOfDay(), $clock->startOfDay($date));
            $this->assertSameMoment($carbon->endOfDay(), $clock->endOfDay($date));
            $this->assertSameMoment($carbon->startOfMonth(), $clock->startOfMonth($date));
            $this->assertSameMoment($carbon->endOfMonth(), $clock->endOfMonth($date));
            $this->assertSameMoment($carbon->startOfYear(), $clock->startOfYear($date));
            $this->assertSameMoment($carbon->endOfYear(), $clock->endOfYear($date));
        }
    }

    public function testCreatesDates(): void
    {
        $clock = $this->clock();

        self::assertSame('2027-05-01 00:00:00.000000', $clock->createDate(2027, 5, 1)->format('Y-m-d H:i:s.u'));
        self::assertSame('2027-05-01 09:05:00.000000', $clock->createDateTime(2027, 5, 1, 9, 5)->format('Y-m-d H:i:s.u'));
        self::assertSame('2027-01-15 09:00:00.000000 Europe/Prague', $clock->createFromTimestamp(1800000000)->format('Y-m-d H:i:s.u e'));
        self::assertSame('2027-05-01 00:00:00', $clock->createFromFormat('j.n.Y', '1.5.2027')->format('Y-m-d H:i:s'));
        self::assertSame(['2027-03-10', '2027-03-09', '2027-03-11'], [
            $clock->toDateString($clock->today()),
            $clock->toDateString($clock->yesterday()),
            $clock->toDateString($clock->tomorrow()),
        ]);
        self::assertSame('2027-03-01 00:00:00.000000', $clock->firstDayOfMonth()->format('Y-m-d H:i:s.u'));
        self::assertSame('2027-03-31 23:59:59.999999', $clock->lastDayOfMonth()->format('Y-m-d H:i:s.u'));
    }

    public function testRefusesAValueInAnotherFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->clock()->createFromFormat('Y-m-d', '1.5.2027');
    }

    #[DataProvider('dates')]
    public function testParsesADate(string $date): void
    {
        $this->assertSameMoment(new \DateTimeImmutable($date . ' 00:00:00'), $this->clock()->parseDate($date));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function dates(): iterable
    {
        yield ['2027-02-28'];
        yield ['2028-02-29'];
        yield ['2027-03-28'];
        yield ['2027-10-31'];
        yield ['0999-01-01'];
    }

    public function testParsesADateInTheDefaultTimezone(): void
    {
        $clock = $this->clock();
        \date_default_timezone_set('Asia/Tokyo');

        self::assertSame('2027-05-01 00:00:00.000000 Asia/Tokyo', $clock->parseDate('2027-05-01')->format('Y-m-d H:i:s.u e'));
    }

    #[DataProvider('invalidDates')]
    public function testRefusesAnInvalidDate(string $date): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->clock()->parseDate($date);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidDates(): iterable
    {
        yield ['2027-02-30'];
        yield ['2027-02-29'];
        yield ['2027-13-01'];
        yield ['2027-00-10'];
        yield ['2027-01-00'];
        yield ['0000-00-00'];
        yield ['2027-2-3'];
        yield ['27-02-03'];
        yield ['1.5.2027'];
        yield ['2027-05-01 10:00'];
        yield [' 2027-05-01'];
        yield ["2027-05-01\n"];
        yield ["2027-05-01\0"];
        yield ['tomorrow'];
        yield [''];
    }

    public function testCreateFromFormatMovesANonexistentDate(): void
    {
        self::assertSame('2027-03-02', $this->clock()->createFromFormat('Y-m-d', '2027-02-30')->format('Y-m-d'));
    }

    public function testComparesDates(): void
    {
        $clock = $this->clock();
        $a = $clock->createDateTime(2027, 3, 10, 8, 0);
        $b = $clock->createDateTime(2027, 3, 17, 20, 30);

        self::assertTrue($clock->isPast($a));
        self::assertFalse($clock->isPast($b));
        self::assertTrue($clock->isFuture($b));
        self::assertTrue($clock->isToday($a));
        self::assertFalse($clock->isToday($b));
        self::assertTrue($clock->isBefore($a, $b));
        self::assertFalse($clock->isBefore($a, $a));
        self::assertTrue($clock->isBeforeOrEqual($a, $a));
        self::assertTrue($clock->isAfter($b, $a));
        self::assertFalse($clock->isAfter($a, $a));
        self::assertTrue($clock->isAfterOrEqual($a, $a));
        self::assertTrue($clock->isBetween($a, $a, $b));
        self::assertTrue($clock->isBetween($b, $a, $b));
        self::assertFalse($clock->isBetween($b, $a, $a));
        self::assertTrue($clock->isSameAs('Y-m', $a, $b));
        self::assertTrue($clock->isSameDayOfWeek($a, $b));
        self::assertSame($a, $clock->earliest($b, $a));
        self::assertSame($b, $clock->latest($b, $a));
        self::assertSame(7, $clock->diffInDays($b, $a));
        self::assertSame(-10830.0, $clock->diffInMinutes($b, $a));
        self::assertSame(180.5, $clock->diffInHours($a, $b));
    }

    public function testDescribesADate(): void
    {
        $clock = $this->clock();
        $saturday = $clock->createDateTime(2028, 2, 26, 7, 45);

        self::assertEquals(new DateInfo(26, 2, 2028, 29, 6, true), $clock->getDateInfo($saturday));
        self::assertSame(465, $clock->minutesOfDay($saturday));
        self::assertSame([1, 1, 2, 5], \array_map(
            static fn (int $day): int => $clock->weekOfMonth($clock->createDate(2027, 3, $day)),
            [1, 7, 8, 29],
        ));
    }

    public function testListsDatesIncludingBothEnds(): void
    {
        $clock = $this->clock();
        $dates = $clock->datesBetween($clock->createDate(2027, 3, 27), $clock->createDate(2027, 3, 29));

        self::assertSame(['2027-03-27', '2027-03-28', '2027-03-29'], \array_map($clock->toDateString(...), $dates));
    }

    #[DataProvider('momentsAroundSummerTime')]
    public function testConvertsTimezonesAroundSummerTime(string $utc, string $prague, string $newYork): void
    {
        $clock = $this->clock();
        $dateTime = new \DateTimeImmutable($utc . ' UTC');
        $inPrague = $clock->toDefaultTimezone($dateTime);
        $inNewYork = $clock->toTimezone($inPrague, 'America/New_York');

        self::assertSame($prague . ' Europe/Prague', $inPrague->format('Y-m-d H:i P e'));
        self::assertSame($newYork . ' America/New_York', $inNewYork->format('Y-m-d H:i P e'));
        self::assertSame($utc . ' UTC', $clock->toUtc($inNewYork)->format('Y-m-d H:i e'));
        self::assertEquals($inPrague, $clock->parseUtc($utc));
        self::assertSame($prague . ' Europe/Prague', $clock->parseUtc($utc)->format('Y-m-d H:i P e'));

        $carbon = CarbonImmutable::instance($dateTime);
        $this->assertSameMoment($carbon->setTimezone('Europe/Prague'), $inPrague);
        $this->assertSameMoment($carbon->setTimezone('America/New_York'), $inNewYork);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function momentsAroundSummerTime(): iterable
    {
        yield 'before summer time' => ['2027-03-28 00:59', '2027-03-28 01:59 +01:00', '2027-03-27 20:59 -04:00'];
        yield 'after summer time starts' => ['2027-03-28 01:00', '2027-03-28 03:00 +02:00', '2027-03-27 21:00 -04:00'];
        yield 'first 02:30' => ['2027-10-31 00:30', '2027-10-31 02:30 +02:00', '2027-10-30 20:30 -04:00'];
        yield 'second 02:30' => ['2027-10-31 01:30', '2027-10-31 02:30 +01:00', '2027-10-30 21:30 -04:00'];
        yield 'hour skipped in Prague' => ['2027-03-28 02:30', '2027-03-28 04:30 +02:00', '2027-03-27 22:30 -04:00'];
    }

    public function testConversionKeepsMicrosecondsAndReturnsAPlainDate(): void
    {
        $clock = $this->clock();
        $dateTime = new DatePoint('2027-05-01 10:20:30.123456 UTC');

        $this->assertSameMoment(new \DateTimeImmutable('2027-05-01 19:20:30.123456 Asia/Tokyo'), $clock->toTimezone($dateTime, 'Asia/Tokyo'));
        $this->assertSameMoment(new \DateTimeImmutable('2027-05-01 10:20:30.123456 UTC'), $clock->toUtc($dateTime));
        $this->assertSameMoment(new \DateTimeImmutable('2027-05-01 12:20:30.123456 Europe/Prague'), $clock->toDefaultTimezone($dateTime));
    }

    public function testDefaultTimezoneIsReadWhenConverting(): void
    {
        $clock = $this->clock();
        \date_default_timezone_set('Asia/Tokyo');

        self::assertSame('2027-05-01 19:00 Asia/Tokyo', $clock->toDefaultTimezone(new \DateTimeImmutable('2027-05-01 10:00 UTC'))->format('Y-m-d H:i e'));
        self::assertSame('2027-05-01 19:00 Asia/Tokyo', $clock->parseUtc('2027-05-01 10:00')->format('Y-m-d H:i e'));
    }

    #[DataProvider('utcTexts')]
    public function testParsesUtc(string $text, string $expected): void
    {
        $this->assertSameMoment(new \DateTimeImmutable($expected), $this->clock()->parseUtc($text));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function utcTexts(): iterable
    {
        yield ['2027-05-01', '2027-05-01 02:00:00'];
        yield ['2027-05-01 10:20:30.123456', '2027-05-01 12:20:30.123456'];
        yield ['2027-05-01T10:20:30Z', '2027-05-01 12:20:30'];
        yield ['2027-05-01T10:20:30+05:00', '2027-05-01 07:20:30'];
        yield ['2027-05-01 10:20:30 America/New_York', '2027-05-01 16:20:30'];
        yield ['@1800000000', '2027-01-15 09:00:00'];
        yield ['now', self::NOW];
        yield ['today', '2027-03-10 01:00:00'];
    }

    public function testRefusesAnUnknownTimezone(): void
    {
        $this->expectException(\DateInvalidTimeZoneException::class);

        $this->clock()->toTimezone(new \DateTimeImmutable('2027-05-01'), 'Europe/Pragu');
    }

    private function clock(): SystemClock
    {
        return new SystemClock(new MockClock(self::NOW, 'Europe/Prague'));
    }

    private function assertSameMoment(\DateTimeInterface $expected, \DateTimeImmutable $actual): void
    {
        self::assertSame(\DateTimeImmutable::class, $actual::class);
        self::assertSame($expected->format('Y-m-d H:i:s.u P'), $actual->format('Y-m-d H:i:s.u P'));
    }
}
