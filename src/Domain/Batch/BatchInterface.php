<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Batch;

interface BatchInterface
{
    /**
     * Does the work for every record on its own. One that fails is logged and does not stop the others,
     * and nothing half-changed is saved with the next one. All entities are detached after every record,
     * so the work loads its record by the id.
     *
     * An exception thrown by `$ids` itself is not caught.
     *
     * @template T of int|string|\Stringable
     *
     * @param iterable<T> $ids
     * @param \Closure(T): (int|void) $work may return how much the record adds to `done`, 0 when it was
     *                                      skipped. Without a value it adds 1.
     * @param string $failureMessage logged for every record that failed, {id} stands for its id
     * @param class-string<\Throwable> ...$stopOn exceptions that end the batch, there is no use in going on
     */
    public function run(iterable $ids, \Closure $work, string $failureMessage, string ...$stopOn): BatchResult;
}
