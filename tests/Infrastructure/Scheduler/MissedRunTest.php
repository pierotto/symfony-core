<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Infrastructure\Scheduler\MissedRunListener;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\CaughtUpMessage;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\CaughtUpService;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\RelayedService;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\RunRecorder;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\SchedulerKernel;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\SkippedMessage;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\SkippedService;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Psr\Container\ContainerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\EventListener\DispatchSchedulerEventListener;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;

final class MissedRunTest extends TestCase
{
    use ClockSensitiveTrait;

    private const string ENV = 'SYMFONY_CORE_TEST_SCHEDULER_MAX_DELAY';
    private const array CAUGHT_UP = ['caught up command', 'caught up method command', 'caught up service'];
    private const array ALL = [...self::CAUGHT_UP, 'skipped command', 'skipped service'];

    protected function tearDown(): void
    {
        unset($_ENV[self::ENV]);
    }

    /**
     * @param array{scheduler_max_delay?: int|null} $config
     * @param list<string> $expectedRuns
     */
    #[DataProvider('outages')]
    public function testWorkerAfterAnOutage(array $config, string $restartedAt, array $expectedRuns, int $warnings): void
    {
        $kernel = $this->boot($config);
        self::mockTime('2027-03-01 05:00 UTC');
        self::assertSame([], $this->work($kernel));

        self::mockTime($restartedAt . ' UTC');

        self::assertEqualsCanonicalizing($expectedRuns, $this->work($kernel));
        self::assertCount($warnings, $this->warnings($kernel));
    }

    /**
     * @return iterable<string, array{array{scheduler_max_delay?: int|null}, string, list<string>, int}>
     */
    public static function outages(): iterable
    {
        yield 'on time' => [['scheduler_max_delay' => 3600], '2027-03-01 06:00:00', self::ALL, 0];
        yield 'short' => [['scheduler_max_delay' => 3600], '2027-03-01 06:20:00', self::ALL, 0];
        yield 'exactly the limit' => [['scheduler_max_delay' => 3600], '2027-03-01 07:00:00', self::ALL, 0];
        yield 'over the limit' => [['scheduler_max_delay' => 3600], '2027-03-01 07:00:01', self::CAUGHT_UP, 2];
        yield 'long' => [['scheduler_max_delay' => 3600], '2027-03-01 19:10:00', self::CAUGHT_UP, 2];
        yield 'long, turned off' => [['scheduler_max_delay' => null], '2027-03-01 19:10:00', self::ALL, 0];
        yield 'long, not configured' => [[], '2027-03-01 19:10:00', self::ALL, 0];
    }

    public function testTimeInAnotherTransportIsNotADelay(): void
    {
        $kernel = $this->bootWithATaskSentToAnotherTransport();
        self::mockTime('2027-03-01 19:00 UTC');

        self::assertSame(['relayed service'], $this->work($kernel, 'async'));
        self::assertSame([], $this->warnings($kernel));
    }

    /**
     * The listener of Symfony dispatches PreRunEvent.
     */
    public function testKnowsWhereTheTaskCameFromBeforePreRunEvent(): void
    {
        $eventDispatcher = $this->eventDispatcher($this->boot(['scheduler_max_delay' => 3600]));
        $priorities = [];
        foreach ($eventDispatcher->getListeners(WorkerMessageReceivedEvent::class) as $listener) {
            if (\is_array($listener) && \is_object($listener[0])) {
                $priorities[$listener[0]::class] = $eventDispatcher->getListenerPriority(WorkerMessageReceivedEvent::class, $listener);
            }
        }

        self::assertArrayHasKey(MissedRunListener::class, $priorities);
        self::assertArrayHasKey(DispatchSchedulerEventListener::class, $priorities);
        self::assertGreaterThan($priorities[DispatchSchedulerEventListener::class], $priorities[MissedRunListener::class]);
    }

    public function testTimeInTheFailureTransportIsNotADelay(): void
    {
        $kernel = $this->bootWithATaskSentToAnotherTransport();
        $relayedService = $kernel->getContainer()->get(RelayedService::class);
        \assert($relayedService instanceof RelayedService);
        $relayedService->isBroken = true;
        self::assertSame([], $this->work($kernel, 'async'));

        $relayedService->isBroken = false;
        self::mockTime('2027-03-01 19:00 UTC');

        self::assertSame(['relayed service'], $this->work($kernel, 'failed'));
        self::assertSame([], $this->warnings($kernel));
    }

    public function testLateTaskIsNotSentToAnotherTransport(): void
    {
        $kernel = $this->boot(['scheduler_max_delay' => 3600]);
        self::mockTime('2027-03-01 05:00 UTC');
        $this->work($kernel, 'scheduler_relayed');
        self::mockTime('2027-03-01 19:00 UTC');
        $this->work($kernel, 'scheduler_relayed');

        self::assertCount(1, $this->warnings($kernel));
        self::assertSame([], $this->work($kernel, 'async'));
    }

    #[DataProvider('messages')]
    public function testSkipsALateMessageUnlessItIsMarked(object $message, bool $isSkipped): void
    {
        $kernel = $this->boot(['scheduler_max_delay' => 3600]);

        self::assertSame($isSkipped, $this->isSkipped($kernel, $message));
        self::assertCount($isSkipped ? 1 : 0, $this->warnings($kernel));
    }

    /**
     * @return iterable<string, array{object, bool}>
     */
    public static function messages(): iterable
    {
        yield 'message' => [new SkippedMessage(), true];
        yield 'marked message' => [new CaughtUpMessage(), false];
        yield 'message for another transport' => [new RedispatchMessage(new SkippedMessage(), 'async'), true];
        yield 'marked message for another transport' => [new RedispatchMessage(new CaughtUpMessage(), 'async'), false];
        yield 'marked message in an envelope' => [new RedispatchMessage(new Envelope(new CaughtUpMessage()), 'async'), false];
        yield 'command' => [new RunCommandMessage('app:skipped'), true];
        yield 'marked command' => [new RunCommandMessage('app:caught-up'), false];
        yield 'alias of a marked command' => [new RunCommandMessage('app:alias --force'), false];
        yield 'marked command on a method' => [new RunCommandMessage('app:group:prune'), false];
        yield 'marked command in quotes' => [new RunCommandMessage("'app:caught-up' --force"), false];
        yield 'marked command named only by its tag' => [new RunCommandMessage('app:tagged'), false];
        yield 'marked command tagged by a compiler pass' => [new RunCommandMessage('app:tagged-late'), false];
        yield 'empty command' => [new RunCommandMessage(''), true];
        yield 'marked name in an argument' => [new RunCommandMessage('app:skipped app:caught-up'), true];
        yield 'service' => [new ServiceCallMessage(SkippedService::class), true];
        yield 'marked service' => [new ServiceCallMessage(CaughtUpService::class), false];
    }

    #[DataProvider('taskNames')]
    public function testWarningNamesTheTaskWithoutItsArguments(object $message, string $task): void
    {
        $kernel = $this->boot(['scheduler_max_delay' => 3600]);
        $this->isSkipped($kernel, $message);

        self::assertSame([[
            'task' => $task,
            'schedule' => 'default',
            'dueAt' => '2027-03-01T06:00:00+00:00',
            'maxDelay' => 3600,
        ]], $this->warnings($kernel));
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function taskNames(): iterable
    {
        yield 'command' => [new RunCommandMessage('app:skipped --token=secret'), 'app:skipped'];
        yield 'service' => [new ServiceCallMessage(SkippedService::class, 'run', ['secret']), SkippedService::class . '::run'];
        yield 'message' => [new SkippedMessage(), SkippedMessage::class];
    }

    public function testReadsTheEnvironmentVariableWhenItBoots(): void
    {
        foreach (['3600' => true, '36000' => false] as $maxDelay => $isSkipped) {
            $_ENV[self::ENV] = (string) $maxDelay;
            $kernel = $this->boot(['scheduler_max_delay' => '%env(' . self::ENV . ')%']);

            self::assertSame($isSkipped, $this->isSkipped($kernel, new SkippedMessage()));
        }
    }

    public function testEnvironmentVariableMayTurnItOff(): void
    {
        $_ENV[self::ENV] = '';
        $kernel = $this->boot(['scheduler_max_delay' => '%env(default::' . self::ENV . ')%']);

        self::assertFalse($this->isSkipped($kernel, new SkippedMessage()));
    }

    #[DataProvider('invalidDelays')]
    public function testRefusesAnInvalidDelay(int|float|string|bool $maxDelay): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.scheduler_max_delay');

        $this->boot(['scheduler_max_delay' => $maxDelay]);
    }

    /**
     * @return iterable<array{int|float|string|bool}>
     */
    public static function invalidDelays(): iterable
    {
        yield [0];
        yield [-60];
        yield [1.5];
        yield ['1 hour'];
        yield [''];
        yield [true];
    }

    #[DataProvider('ordersOfBundles')]
    public function testRefusesToCompileWithoutTheScheduler(bool $isCoreBundleFirst): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"framework"');

        $this->boot(['scheduler_max_delay' => 3600], isSchedulerEnabled: false, isCoreBundleFirst: $isCoreBundleFirst);
    }

    #[DataProvider('ordersOfBundles')]
    public function testWorksInAnyOrderOfBundles(bool $isCoreBundleFirst): void
    {
        $kernel = $this->boot(['scheduler_max_delay' => 3600], isCoreBundleFirst: $isCoreBundleFirst);

        self::assertTrue($this->isSkipped($kernel, new RunCommandMessage('app:skipped')));
        self::assertFalse($this->isSkipped($kernel, new RunCommandMessage('app:caught-up')));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function ordersOfBundles(): iterable
    {
        yield 'first' => [true];
        yield 'last' => [false];
    }

    public function testDoesNotNeedTheSchedulerUntilItIsConfigured(): void
    {
        self::assertSame('booted', $this->bootWithoutScheduler());
        self::assertStringContainsString('composer require symfony/scheduler', $this->bootWithoutScheduler('3600'));
    }

    private function bootWithoutScheduler(string ...$arguments): string
    {
        $command = [\PHP_BINARY, __DIR__ . '/Fixture/boot_without_scheduler.php', ...$arguments];
        \exec(\implode(' ', \array_map(\escapeshellarg(...), $command)) . ' 2>&1', $output);

        return \implode("\n", $output);
    }

    /**
     * @param array{scheduler_max_delay?: scalar|null} $config
     */
    private function boot(array $config, bool $isSchedulerEnabled = true, bool $isCoreBundleFirst = true): SchedulerKernel
    {
        $kernel = new SchedulerKernel($config, $isSchedulerEnabled, $isCoreBundleFirst);
        $kernel->boot();
        // FrameworkBundle registers its handler only when the boot gets that far.
        \restore_exception_handler();

        return $kernel;
    }

    private function bootWithATaskSentToAnotherTransport(): SchedulerKernel
    {
        $kernel = $this->boot(['scheduler_max_delay' => 3600]);
        self::mockTime('2027-03-01 05:00 UTC');
        $this->work($kernel, 'scheduler_relayed');
        self::mockTime('2027-03-01 06:10 UTC');
        self::assertSame([], $this->work($kernel, 'scheduler_relayed'));

        return $kernel;
    }

    /**
     * Runs a worker until it has nothing to do.
     *
     * @return list<string> what it ran
     */
    private function work(SchedulerKernel $kernel, string $transportName = 'scheduler_default'): array
    {
        $container = $kernel->getContainer();
        $receivers = $container->get('test.receivers');
        \assert($receivers instanceof ContainerInterface);
        $transport = $receivers->get($transportName);
        \assert($transport instanceof TransportInterface);
        $bus = $container->get('test.message_bus');
        \assert($bus instanceof MessageBusInterface);
        $runRecorder = $container->get(RunRecorder::class);
        \assert($runRecorder instanceof RunRecorder);

        $stopWhenIdle = static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        };
        $eventDispatcher = $this->eventDispatcher($kernel);
        $eventDispatcher->addListener(WorkerRunningEvent::class, $stopWhenIdle);
        new Worker([$transportName => $transport], $bus, $eventDispatcher)->run();
        $eventDispatcher->removeListener(WorkerRunningEvent::class, $stopWhenIdle);

        return $runRecorder->runs;
    }

    /**
     * The run was due 4 hours ago.
     */
    private function isSkipped(SchedulerKernel $kernel, object $message): bool
    {
        self::mockTime('2027-03-01 10:00 UTC');
        $context = new MessageContext('default', 'id', new PeriodicalTrigger('1 day'), new \DateTimeImmutable('2027-03-01 06:00 UTC'));
        $event = new PreRunEvent(new Schedule(), $context, $message);
        $this->eventDispatcher($kernel)->dispatch($event);

        return $event->shouldCancel();
    }

    private function eventDispatcher(SchedulerKernel $kernel): EventDispatcherInterface
    {
        $eventDispatcher = $kernel->getContainer()->get('event_dispatcher');
        \assert($eventDispatcher instanceof EventDispatcherInterface);

        return $eventDispatcher;
    }

    /**
     * @return list<mixed[]>
     */
    private function warnings(SchedulerKernel $kernel): array
    {
        $logger = $kernel->getContainer()->get('logger');
        \assert($logger instanceof RecordingLogger);

        return \array_column(\array_filter($logger->records, static fn (array $record): bool => LogLevel::WARNING === $record[0]), 2);
    }
}
