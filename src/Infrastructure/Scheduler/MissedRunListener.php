<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Scheduler;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final readonly class MissedRunListener
{
    /** @var \WeakMap<MessageContext, true> */
    private \WeakMap $relayedRuns;

    /**
     * @param int|null $maxDelay seconds, null when an environment variable turned the limit off
     * @param list<string> $catchUpCommands names and aliases of the marked commands
     * @param list<string> $catchUpServices ids of the marked services
     * @param ContainerInterface $container transports by their names
     */
    public function __construct(
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?int $maxDelay,
        private array $catchUpCommands,
        private array $catchUpServices,
        private ContainerInterface $container,
    ) {
        /** @var \WeakMap<MessageContext, true> $relayedRuns */
        $relayedRuns = new \WeakMap();
        $this->relayedRuns = $relayedRuns;
    }

    /**
     * A task sent on to another transport, or to the failure one, keeps the time it was due and gets
     * a PreRunEvent there again. The scheduler has already decided about it, and only this event
     * knows where the message came from.
     */
    public function onMessageReceived(WorkerMessageReceivedEvent $event): void
    {
        $context = $event->getEnvelope()->last(ScheduledStamp::class)?->messageContext;
        if (null === $context) {
            return;
        }

        $receiverName = $event->getReceiverName();
        $receiver = $this->container->has($receiverName) ? $this->container->get($receiverName) : null;
        if (!$receiver instanceof SchedulerTransport) {
            $this->relayedRuns[$context] = true;
        }
    }

    public function onPreRun(PreRunEvent $event): void
    {
        $context = $event->getMessageContext();
        if (null === $this->maxDelay
            || isset($this->relayedRuns[$context])
            || $context->triggeredAt >= $this->clock->subSeconds($this->clock->now(), $this->maxDelay)) {
            return;
        }

        $message = $this->unwrap($event->getMessage());
        if ($this->catchesUp($message)) {
            return;
        }

        $event->shouldCancel(true);
        $this->logger->warning('Scheduled task "{task}" of the schedule "{schedule}" was due at {dueAt}, more than {maxDelay} seconds ago, and is skipped.', [
            'task' => $this->taskName($message),
            'schedule' => $context->name,
            'dueAt' => $context->triggeredAt->format(\DATE_ATOM),
            'maxDelay' => $this->maxDelay,
        ]);
    }

    /**
     * Symfony 8.1 passes a message for another transport in its wrapper.
     */
    private function unwrap(object $message): object
    {
        if ($message instanceof RedispatchMessage) {
            $message = $message->envelope;
        }

        return $message instanceof Envelope ? $message->getMessage() : $message;
    }

    private function catchesUp(object $message): bool
    {
        return match (true) {
            $message instanceof RunCommandMessage => \in_array($this->commandName($message), $this->catchUpCommands, true),
            $message instanceof ServiceCallMessage => \in_array($message->getServiceId(), $this->catchUpServices, true),
            default => [] !== new \ReflectionClass($message)->getAttributes(CatchUpMissedRun::class),
        };
    }

    /**
     * The text of a message may contain a password or a token among its arguments.
     */
    private function taskName(object $message): string
    {
        return match (true) {
            $message instanceof RunCommandMessage => $this->commandName($message) ?? $message::class,
            $message instanceof ServiceCallMessage => $message->getServiceId() . '::' . $message->getMethod(),
            default => $message::class,
        };
    }

    private function commandName(RunCommandMessage $message): ?string
    {
        return new StringInput($message->input)->getFirstArgument();
    }
}
