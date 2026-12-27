<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\RateLimit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\RateLimit\RetryAfter;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RetryAfterTest extends TestCase
{
    use ClockSensitiveTrait;

    /**
     * The offsets leave the test half a second to run.
     */
    #[DataProvider('offsets')]
    public function testCountsSecondsRoundedUp(string $offset, int $expected): void
    {
        self::assertSame($expected, RetryAfter::seconds(new \DateTimeImmutable($offset)));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function offsets(): iterable
    {
        yield 'long past' => ['-1 hour', 0];
        yield 'less than a second ago' => ['-300 milliseconds', 0];
        yield 'now' => ['now', 0];
        yield 'a part of a second' => ['+600 milliseconds', 1];
        yield 'whole seconds' => ['+10 seconds', 10];
        yield 'seconds and a part' => ['+10600 milliseconds', 11];
        yield 'another timezone' => ['+10600 milliseconds Asia/Tokyo', 11];
    }

    #[DataProvider('policies')]
    public function testClientThatWaitsIsAccepted(string $policy): void
    {
        // The limiter ignores the frozen clock.
        self::mockTime('2020-01-01');
        $limiter = new RateLimiterFactory([
            'id' => 'test',
            'policy' => $policy,
            'limit' => 1,
            'interval' => '1 second',
            'rate' => ['interval' => '1 second'],
        ], new InMemoryStorage())->create();
        $limiter->consume();
        $rateLimit = $limiter->consume();
        self::assertFalse($rateLimit->isAccepted());

        $seconds = RetryAfter::seconds($rateLimit->getRetryAfter());
        self::assertGreaterThan(0, $seconds);
        self::assertLessThanOrEqual(3, $seconds);

        \sleep($seconds);
        self::assertTrue($limiter->consume()->isAccepted());
    }

    /**
     * @return iterable<array{string}>
     */
    public static function policies(): iterable
    {
        yield ['fixed_window'];
        yield ['sliding_window'];
        yield ['token_bucket'];
    }
}
