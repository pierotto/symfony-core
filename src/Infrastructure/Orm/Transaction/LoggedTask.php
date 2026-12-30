<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Transaction;

use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitTaskInterface;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
final readonly class LoggedTask implements AfterCommitTaskInterface
{
    /**
     * @param AfterCommitTaskInterface|\Closure(): mixed $task
     */
    public function __construct(
        private AfterCommitTaskInterface|\Closure $task,
        private LoggerInterface $logger,
    ) {
    }

    public function run(): void
    {
        try {
            $this->task instanceof \Closure ? ($this->task)() : $this->task->run();
        } catch (\Throwable $exception) {
            $this->logger->error('Work after a commit failed, the change itself is saved.', $this->context($exception));
        }
    }

    public function discard(): void
    {
        if ($this->task instanceof \Closure) {
            return;
        }

        try {
            $this->task->discard();
        } catch (\Throwable $exception) {
            $this->logger->error('Work of a rolled back transaction could not be discarded.', $this->context($exception));
        }
    }

    /**
     * @return array{task: string, exception: \Throwable}
     */
    private function context(\Throwable $exception): array
    {
        return ['task' => $this->task::class, 'exception' => $exception];
    }
}
