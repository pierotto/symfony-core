<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Cache;

use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;

interface PublicCacheInvalidatorInterface
{
    /**
     * Drops the cache now, or at the end of the outermost `holdWhile()`. Only a change that no flush of
     * a marked entity makes needs it, such as a query.
     *
     * @throws PublicCacheNotDroppedException
     */
    public function invalidate(): void;

    /**
     * Runs work that saves inside a transaction and drops the cache only once it is over. The work has to
     * contain the whole transaction: dropped before the commit, the cache is filled again with the old data
     * and nothing drops it after that.
     *
     * A call inside another one leaves the cache to the outermost one.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws PublicCacheNotDroppedException when the work succeeded and the cache could not be dropped
     * @throws \Throwable whatever the work throws, even when the cache could not be dropped either
     *
     * @return T
     */
    public function holdWhile(callable $work): mixed;
}
