<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Transaction;

use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;

interface TransactionInterface
{
    /**
     * Runs the work in one transaction, saves its changes and returns its result. When anything fails,
     * nothing is saved and the exception is thrown on.
     *
     * The entities in `$lock` are locked in the given order and read again before the work starts, so it
     * decides by their current state. Unsaved changes made to them before the call are lost.
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @throws EntityNotFoundException when an entity to lock does not exist anymore
     * @throws \Throwable whatever the work or saving throws
     *
     * @return T
     */
    public function run(\Closure $work, object ...$lock): mixed;
}
