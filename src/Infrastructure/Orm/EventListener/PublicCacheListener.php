<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Pierotto\SymfonyCore\Domain\Cache\InvalidatesPublicCacheInterface;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;

/**
 * What is being saved is known only in onFlush, before the change is committed. The cache is dropped first
 * in postFlush, so that a failure of another listener cannot prevent it. A failed drop waits for
 * PublicCacheFailureListener, so that it does not stop the others either.
 */
final class PublicCacheListener
{
    private bool $isPublicContentChanged = false;

    private ?PublicCacheNotDroppedException $failure = null;

    public function __construct(private readonly PublicCacheInvalidatorInterface $publicCacheInvalidator)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // Never set back to false here: another entity manager may flush before this flush ends.
        if ($this->changesPublicContent($args->getObjectManager()->getUnitOfWork())) {
            $this->isPublicContentChanged = true;
        }
    }

    public function postFlush(): void
    {
        $this->drop();
    }

    /**
     * Doctrine clears the entity manager after a failed flush. When the connection was lost during the commit,
     * the change may be saved. The failure is only logged here, the caller gets the one of the flush.
     */
    public function onClear(): void
    {
        $this->drop();
        $this->failure = null;
    }

    public function takeFailure(): ?PublicCacheNotDroppedException
    {
        $failure = $this->failure;
        $this->failure = null;

        return $failure;
    }

    private function drop(): void
    {
        if (!$this->isPublicContentChanged) {
            return;
        }

        $this->isPublicContentChanged = false;

        try {
            $this->publicCacheInvalidator->invalidate();
        } catch (PublicCacheNotDroppedException $exception) {
            $this->failure = $exception;
        }
    }

    private function changesPublicContent(UnitOfWork $unitOfWork): bool
    {
        $entities = [
            ...$unitOfWork->getScheduledEntityInsertions(),
            ...$unitOfWork->getScheduledEntityUpdates(),
            ...$unitOfWork->getScheduledEntityDeletions(),
        ];
        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            $entities[] = $collection->getOwner();
        }

        return \array_any($entities, static fn (?object $entity): bool => $entity instanceof InvalidatesPublicCacheInterface);
    }
}
