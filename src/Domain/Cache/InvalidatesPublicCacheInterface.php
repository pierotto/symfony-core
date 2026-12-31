<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Cache;

/**
 * An entity shown on public pages. Saving a change of it, or of its collection alone, drops their cache.
 */
interface InvalidatesPublicCacheInterface
{
}
