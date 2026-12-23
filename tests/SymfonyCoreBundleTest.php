<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;

final class SymfonyCoreBundleTest extends TestCase
{
    private const string ENV = 'SYMFONY_CORE_TEST_TIMEZONE';

    private string $originalTimezone;

    protected function setUp(): void
    {
        $this->originalTimezone = \date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        \date_default_timezone_set($this->originalTimezone);
        unset($_ENV[self::ENV]);
    }

    #[DataProvider('timezones')]
    public function testSetsTheDefaultTimezone(string $timezone, string $expectedTime): void
    {
        $clock = $this->boot(['timezone' => $timezone]);

        self::assertSame($timezone, \date_default_timezone_get());
        self::assertSame($timezone, $clock->now()->getTimezone()->getName());
        self::assertSame($expectedTime, $clock->parseUtc('2027-07-01 12:00:00')->format('H:i'));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function timezones(): iterable
    {
        yield ['America/New_York', '08:00'];
        yield ['Asia/Tokyo', '21:00'];
    }

    public function testReadsTheEnvironmentVariableWhenItBoots(): void
    {
        foreach (['America/New_York', 'Asia/Tokyo'] as $timezone) {
            $_ENV[self::ENV] = $timezone;
            $this->boot(['timezone' => '%env(' . self::ENV . ')%']);

            self::assertSame($timezone, \date_default_timezone_get());
        }
    }

    /**
     * @param array{timezone?: null} $config
     */
    #[DataProvider('configurationsWithoutATimezone')]
    public function testKeepsTheTimezoneOfPhpWithoutConfiguration(array $config): void
    {
        \date_default_timezone_set('Asia/Tokyo');

        $this->boot($config);

        self::assertSame('Asia/Tokyo', \date_default_timezone_get());
    }

    /**
     * @param array{timezone?: null} $config
     */
    #[DataProvider('configurationsWithoutATimezone')]
    public function testAllowsAnyOrderOfBundlesWithoutATimezone(array $config): void
    {
        \date_default_timezone_set('Asia/Tokyo');

        $this->boot($config, isCoreBundleFirst: false);

        self::assertSame('Asia/Tokyo', \date_default_timezone_get());
    }

    /**
     * @return iterable<array{array{timezone?: null}}>
     */
    public static function configurationsWithoutATimezone(): iterable
    {
        yield [[]];
        yield [['timezone' => null]];
    }

    public function testLoggerCreatedByTheFrameworkBundleHasTheTimezone(): void
    {
        $kernel = $this->bootKernel(['timezone' => 'Asia/Tokyo']);

        self::assertTrue($kernel->getContainer()->initialized('logger'));

        $logger = $kernel->getContainer()->get('logger');
        \assert($logger instanceof TimezoneLogger);
        self::assertSame('Asia/Tokyo', $logger->timezone);
    }

    #[DataProvider('timezonesOfALateBundle')]
    public function testRefusesToCompileWithATimezoneWhenTheBundleIsNotFirst(string $timezone): void
    {
        $_ENV[self::ENV] = 'Asia/Tokyo';

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('config/bundles.php');

        $this->boot(['timezone' => $timezone], isCoreBundleFirst: false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function timezonesOfALateBundle(): iterable
    {
        yield 'value' => ['Asia/Tokyo'];
        yield 'environment variable' => ['%env(' . self::ENV . ')%'];
    }

    #[DataProvider('invalidTimezones')]
    public function testRefusesAnInvalidTimezone(string $timezone): void
    {
        $this->assertBootFails($timezone, $timezone);
    }

    #[DataProvider('invalidTimezones')]
    public function testRefusesAnInvalidTimezoneFromTheEnvironment(string $timezone): void
    {
        $_ENV[self::ENV] = $timezone;

        $this->assertBootFails('%env(' . self::ENV . ')%', $timezone);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidTimezones(): iterable
    {
        yield ['Europe/Pragu'];
        yield ['+02:00'];
        yield [''];
    }

    private function assertBootFails(string $configured, string $reported): void
    {
        try {
            $this->boot(['timezone' => $configured]);
            self::fail('The kernel booted.');
        } catch (InvalidConfigurationException $exception) {
            self::assertStringContainsString('symfony_core.timezone', $exception->getMessage());
            self::assertStringContainsString('"' . $reported . '"', $exception->getMessage());
        }

        self::assertSame($this->originalTimezone, \date_default_timezone_get());
    }

    /**
     * @param array{timezone?: string|null} $config
     */
    private function boot(array $config, bool $isCoreBundleFirst = true): ClockInterface
    {
        $clock = $this->bootKernel($config, $isCoreBundleFirst)->getContainer()->get('test.clock');
        \assert($clock instanceof ClockInterface);

        return $clock;
    }

    /**
     * @param array{timezone?: string|null} $config
     */
    private function bootKernel(array $config, bool $isCoreBundleFirst = true): TimezoneKernel
    {
        $kernel = new TimezoneKernel($config, $isCoreBundleFirst);
        $kernel->boot();
        // FrameworkBundle registers its handler only when the boot gets that far.
        \restore_exception_handler();

        return $kernel;
    }
}
