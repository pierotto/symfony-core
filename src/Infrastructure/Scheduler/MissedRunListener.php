<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Scheduler;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Scheduler\CatchUpMissedRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;

final readonly class MissedRunListener
{
    /**
     * @param int|null $maxDelay seconds, null when an environment variable turned the limit off
     * @param list<string> $catchUpCommands names and aliases of the marked commands
     * @param list<string> $catchUpServices ids of the marked services
     */
    public function __construct(
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private ?int $maxDelay,
        private array $catchUpCommands,
        private array $catchUpServices,
    ) {
    }

    public function __invoke(PreRunEvent $event): void
    {
        $context = $event->getMessageContext();
        if (null === $this->maxDelay
            || $context->triggeredAt >= $this->clock->subSeconds($this->clock->now(), $this->maxDelay)) {
            return;
        }

        $message = $this->unwrap($event->getMessage());
        if ($this->catchesUp($message)) {
            return;
        }

        $event->shouldCancel(true);
        $this->logger->warning('Scheduled task "{task}" of the schedule "{schedule}" was due at {dueAt}, more than {maxDelay} seconds ago, and is skipped.', [
            'task' => $message instanceof \Stringable ? (string) $message : $message::class,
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
            $message instanceof RunCommandMessage => \in_array(\strtok($message->input, ' '), $this->catchUpCommands, true),
            $message instanceof ServiceCallMessage => \in_array($message->getServiceId(), $this->catchUpServices, true),
            default => [] !== new \ReflectionClass($message)->getAttributes(CatchUpMissedRun::class),
        };
    }
}
