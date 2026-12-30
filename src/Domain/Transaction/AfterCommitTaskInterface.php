<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Transaction;

/**
 * At most one of the methods is called, once. Neither is when the commit itself fails, because the change may
 * be saved, or when the process dies first, the task is only in memory.
 */
interface AfterCommitTaskInterface
{
    /**
     * The change is saved, do the work.
     */
    public function run(): void;

    /**
     * The change was rolled back, clean up what was prepared for it.
     */
    public function discard(): void;
}
