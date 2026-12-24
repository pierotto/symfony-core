<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Mailer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Tests\Infrastructure\Mailer\Fixture\MailerKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

final class SmtpTimeoutTest extends TestCase
{
    private const string ENV = 'SYMFONY_CORE_TEST_SMTP_TIMEOUT';
    private const string DSN_ENV = 'SYMFONY_CORE_TEST_MAILER_DSN';

    /** @var resource */
    private mixed $server;
    private string $address;

    protected function setUp(): void
    {
        // The system accepts the connection, nobody ever answers it.
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        \assert(\is_resource($server));
        $this->server = $server;
        $this->address = (string) \stream_socket_get_name($server, false);
    }

    protected function tearDown(): void
    {
        \fclose($this->server);
        unset($_ENV[self::ENV], $_ENV[self::DSN_ENV]);
        \ini_restore('default_socket_timeout');
    }

    #[DataProvider('silentServers')]
    public function testStopsWaitingForASilentServer(string $dsn, float $expectedSeconds): void
    {
        self::assertWaited($expectedSeconds, $this->secondsToFail(0.2, $dsn));
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function silentServers(): iterable
    {
        yield 'smtp' => ['smtp://%1$s', 0.2];
        yield 'smtps' => ['smtps://%1$s', 0.2];
        yield 'factory of a bridge' => ['bridge+smtp://%1$s', 0.2];
        yield 'failover' => ['failover(smtp://%1$s smtp://%1$s)', 0.4];
        yield 'roundrobin' => ['roundrobin(smtp://%1$s smtp://%1$s)', 0.4];
    }

    #[DataProvider('schemes')]
    public function testTimeoutOfTheDsnWins(string $scheme): void
    {
        self::assertWaited(0.2, $this->secondsToFail(20, $scheme . '://%s?timeout=0.2'));
    }

    #[DataProvider('schemes')]
    public function testRefusesAnInvalidTimeoutOfTheDsn(string $scheme): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout');

        $this->secondsToFail(0.2, $scheme . '://%s?timeout=0');
    }

    /**
     * @return iterable<array{string}>
     */
    public static function schemes(): iterable
    {
        yield ['smtp'];
        yield ['bridge+smtp'];
    }

    public function testAppliesToEveryTransport(): void
    {
        $_ENV[self::DSN_ENV] = 'smtp://' . $this->address;
        $transports = $this->transports([['smtp_timeout' => 0.2]], ['transports' => [
            'main' => 'null://null',
            'other' => '%env(' . self::DSN_ENV . ')%',
        ]]);
        $email = $this->email();
        $email->getHeaders()->addTextHeader('X-Transport', 'other');

        self::assertWaited(0.2, $this->secondsToThrow($transports, $email));
    }

    public function testKeepsTheDefaultOfPhpWithoutTheOption(): void
    {
        \ini_set('default_socket_timeout', '1');

        self::assertWaited(1.0, $this->secondsToFail(null, 'smtp://%s'));
    }

    #[DataProvider('environmentVariables')]
    public function testReadsTheEnvironmentVariableWhenItBoots(string $processor, string $value, float $expectedSeconds): void
    {
        $_ENV[self::ENV] = $value;

        self::assertWaited($expectedSeconds, $this->secondsToFail('%env(' . $processor . self::ENV . ')%', 'smtp://%s'));
    }

    /**
     * @return iterable<array{string, string, float}>
     */
    public static function environmentVariables(): iterable
    {
        yield ['float:', '0.2', 0.2];
        yield ['float:', '0.4', 0.4];
        yield ['int:', '1', 1.0];
        yield ['', '0.2', 0.2];
    }

    #[DataProvider('invalidTimeouts')]
    public function testRefusesAnInvalidTimeout(int|float|string|bool $timeout): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.smtp_timeout');

        $this->boot([['smtp_timeout' => $timeout]], ['dsn' => 'null://null']);
    }

    /**
     * @return iterable<array{int|float|string|bool}>
     */
    public static function invalidTimeouts(): iterable
    {
        yield [0];
        yield [-1];
        yield [-0.5];
        yield [\INF];
        yield [''];
        yield ['5 s'];
        yield [true];
        yield [false];
    }

    #[DataProvider('invalidEnvironmentVariables')]
    public function testRefusesAnInvalidTimeoutFromTheEnvironment(string $processor, string $value): void
    {
        $_ENV[self::ENV] = $value;

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.smtp_timeout');

        $this->boot([['smtp_timeout' => '%env(' . $processor . self::ENV . ')%']], ['dsn' => 'null://null']);
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function invalidEnvironmentVariables(): iterable
    {
        yield ['float:', '0'];
        yield ['float:', '-1.5'];
        yield ['int:', '0'];
        yield ['', ''];
        yield ['', 'soon'];
    }

    public function testTextInANumericEnvironmentVariableStopsTheBoot(): void
    {
        $_ENV[self::ENV] = 'soon';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(self::ENV);

        $this->boot([['smtp_timeout' => '%env(float:' . self::ENV . ')%']], ['dsn' => 'null://null']);
    }

    public function testRefusesToCompileWithADisabledMailer(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"framework.mailer" is not enabled');

        $this->boot([['smtp_timeout' => 5]], false);
    }

    public function testAnEnvironmentWithADisabledMailerCanUnsetTheTimeout(): void
    {
        $kernel = $this->boot([['smtp_timeout' => 5], ['smtp_timeout' => null]], false);

        self::assertNull($kernel->getContainer()->getParameter('symfony_core.smtp_timeout'));
    }

    public function testNeedsTheMailerOnlyWithTheTimeout(): void
    {
        self::assertStringContainsString('composer require symfony/mailer', $this->bootWithoutMailer('5'));
        self::assertSame('booted', $this->bootWithoutMailer());
    }

    private static function assertWaited(float $expectedSeconds, float $seconds): void
    {
        self::assertGreaterThan($expectedSeconds - 0.05, $seconds);
        self::assertLessThan($expectedSeconds + 1, $seconds);
    }

    private function bootWithoutMailer(string ...$arguments): string
    {
        $command = [\PHP_BINARY, __DIR__ . '/Fixture/boot_without_mailer.php', ...$arguments];
        \exec(\implode(' ', \array_map(\escapeshellarg(...), $command)) . ' 2>&1', $output);

        return \implode("\n", $output);
    }

    private function secondsToFail(float|string|null $timeout, string $dsn): float
    {
        $_ENV[self::DSN_ENV] = \sprintf($dsn, $this->address);

        return $this->secondsToThrow(
            $this->transports([['smtp_timeout' => $timeout]], ['dsn' => '%env(' . self::DSN_ENV . ')%']),
            $this->email(),
        );
    }

    private function secondsToThrow(TransportInterface $transport, Email $email): float
    {
        $start = \hrtime(true);

        try {
            $transport->send($email);
        } catch (TransportExceptionInterface) {
            return (\hrtime(true) - $start) / 1e9;
        }

        self::fail('The e-mail was sent.');
    }

    private function email(): Email
    {
        return new Email()->from('from@example.com')->to('to@example.com')->text('Hello');
    }

    /**
     * @param list<array{smtp_timeout?: scalar|null}> $coreConfigs
     * @param array<string, mixed> $mailer
     */
    private function transports(array $coreConfigs, array $mailer): TransportInterface
    {
        $transports = $this->boot($coreConfigs, $mailer)->getContainer()->get('test.transports');
        \assert($transports instanceof TransportInterface);

        return $transports;
    }

    /**
     * @param list<array{smtp_timeout?: scalar|null}> $coreConfigs
     * @param array<string, mixed>|false $mailer
     */
    private function boot(array $coreConfigs, array|false $mailer): MailerKernel
    {
        $kernel = new MailerKernel($coreConfigs, $mailer);
        $kernel->boot();
        // FrameworkBundle registers its handler only when the boot gets that far.
        \restore_exception_handler();

        return $kernel;
    }
}
