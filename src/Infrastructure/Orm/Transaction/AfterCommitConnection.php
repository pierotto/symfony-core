<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\Connection;
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitTaskInterface;

/**
 * Not a driver middleware: that one is called before DBAL knows that the transaction has ended. A task
 * that saves something would get a savepoint in a transaction that is already over.
 */
final class AfterCommitConnection extends Connection
{
    /**
     * @var list<array{int, AfterCommitTaskInterface}> the level of the transaction each task waits for
     */
    private array $waiting = [];

    /**
     * @internal use `AfterCommitInterface`, a task given here must not throw
     */
    public function addTask(AfterCommitTaskInterface $task): void
    {
        if ($this->isTransactionActive()) {
            $this->waiting[] = [$this->getTransactionNestingLevel(), $task];

            return;
        }

        $task->run();
    }

    public function commit(): void
    {
        if (1 !== $this->getTransactionNestingLevel() || $this->isRollbackOnly()) {
            try {
                parent::commit();
            } finally {
                // Also after a failure, the outer transaction decides.
                $level = $this->getTransactionNestingLevel();
                foreach ($this->waiting as $i => [$taskLevel]) {
                    $this->waiting[$i][0] = \min($taskLevel, $level);
                }
            }

            return;
        }

        // Taken out first: when the commit fails, on a lost connection for example, nobody knows whether the
        // change is saved. Discarding could then delete what a saved row refers to.
        $tasks = $this->waiting;
        $this->waiting = [];
        parent::commit();

        foreach ($tasks as [, $task]) {
            $task->run();
        }
    }

    public function rollBack(): void
    {
        $level = $this->getTransactionNestingLevel();

        try {
            parent::rollBack();
        } finally {
            $this->discardFrom($level);
        }
    }

    public function close(): void
    {
        parent::close();

        $this->discardFrom(1);
    }

    private function discardFrom(int $level): void
    {
        $discarded = [];
        $kept = [];
        foreach ($this->waiting as $waiting) {
            if ($waiting[0] >= $level) {
                $discarded[] = $waiting[1];
            } else {
                $kept[] = $waiting;
            }
        }

        $this->waiting = $kept;
        foreach ($discarded as $task) {
            $task->discard();
        }
    }
}
