<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Transaction;

interface AfterCommitInterface
{
    /**
     * Does the work once the outermost transaction is committed, or at once when there is none. After
     * a rollback, also one of an inner transaction the work was added in, it is discarded.
     *
     * A failure of the work is only logged: the change is already saved and the caller must not take it
     * for a failed one.
     *
     * @param AfterCommitTaskInterface|\Closure(): mixed $task
     * @param string|null $connection name of the connection whose transaction to wait for, null is the
     *                                one `TransactionInterface` uses
     */
    public function run(AfterCommitTaskInterface|\Closure $task, ?string $connection = null): void;
}
