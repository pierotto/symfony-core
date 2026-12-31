<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;

final readonly class PublicCacheFailureListener
{
    public function __construct(private PublicCacheListener $publicCacheListener)
    {
    }

    /**
     * @throws PublicCacheNotDroppedException
     */
    public function postFlush(PostFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $failure = $this->publicCacheListener->takeFailure($entityManager);
        if (null === $failure) {
            return;
        }

        // Doctrine forgets what it has saved only after this event, which the exception skips. The next flush
        // would delete the rows of a replaced collection again and not insert the new ones.
        $entityManager->clear();

        throw $failure;
    }
}
