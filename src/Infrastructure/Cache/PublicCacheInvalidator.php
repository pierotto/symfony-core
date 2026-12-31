<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Cache;

use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;

final class PublicCacheInvalidator implements PublicCacheInvalidatorInterface
{
    private int $holds = 0;

    private bool $isPending = false;

    public function __construct(private readonly PublicPageCache $publicPageCache)
    {
    }

    /**
     * Drops the cache now, or at the end of the outermost `holdWhile()`.
     *
     * @throws PublicCacheNotDroppedException
     */
    public function invalidate(): void
    {
        if ($this->holds > 0) {
            $this->isPending = true;

            return;
        }

        $this->publicPageCache->clear();
    }

    public function holdWhile(callable $work): mixed
    {
        ++$this->holds;

        try {
            $result = $work();
        } catch (\Throwable $exception) {
            try {
                $this->release();
            } catch (\Throwable) {
                // It would say that the change is saved, which failed work did not do. It is in the log.
            }

            throw $exception;
        }

        $this->release();

        return $result;
    }

    /**
     * Failed work drops the cache too: when the connection is lost during a commit, the change may be saved.
     *
     * @throws PublicCacheNotDroppedException
     */
    private function release(): void
    {
        --$this->holds;

        if (0 === $this->holds && $this->isPending) {
            $this->isPending = false;
            $this->publicPageCache->clear();
        }
    }
}
