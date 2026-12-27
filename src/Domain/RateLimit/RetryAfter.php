<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\RateLimit;

final class RetryAfter
{
    /**
     * Seconds until the moment a rate limiter returned, rounded up, so the client does not come back
     * too early. Never negative.
     *
     * The limiters of Symfony read the real time, so this does too. A frozen clock would give
     * a difference between two unrelated times.
     */
    public static function seconds(\DateTimeImmutable $retryAfter): int
    {
        $now = new \DateTimeImmutable();
        $isPartOfSecondLeft = $retryAfter->getMicrosecond() > $now->getMicrosecond();

        return \max(0, $retryAfter->getTimestamp() - $now->getTimestamp() + ($isPartOfSecondLeft ? 1 : 0));
    }
}
