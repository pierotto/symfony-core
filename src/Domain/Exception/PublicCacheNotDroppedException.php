<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

/**
 * The change is already saved when this is thrown, only the public pages may still show the old data.
 */
final class PublicCacheNotDroppedException extends \RuntimeException
{
    /**
     * @param int $lifetime seconds after which the old data expires by itself
     */
    public function __construct(public readonly int $lifetime, ?\Throwable $previous = null)
    {
        parent::__construct(\sprintf('The change is saved, but the cache of public pages could not be dropped. They may show the old data for up to %d seconds.', $lifetime), previous: $previous);
    }
}
