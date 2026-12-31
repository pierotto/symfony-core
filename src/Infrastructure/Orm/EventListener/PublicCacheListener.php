<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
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
    /**
     * Another entity manager may flush or be cleared before the flush of the first one is committed.
     *
     * @var \WeakMap<EntityManagerInterface, true>
     */
    private \WeakMap $changed;

    /** @var \WeakMap<EntityManagerInterface, PublicCacheNotDroppedException> */
    private \WeakMap $failures;

    public function __construct(private readonly PublicCacheInvalidatorInterface $publicCacheInvalidator)
    {
        $this->changed = new \WeakMap();
        $this->failures = new \WeakMap();
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        if ($this->changesPublicContent($entityManager->getUnitOfWork())) {
            $this->changed[$entityManager] = true;
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $this->drop($args->getObjectManager());
    }

    /**
     * Doctrine clears the entity manager after a failed flush. When the connection was lost during the commit,
     * the change may be saved. The failure is only logged here, the caller gets the one of the flush.
     */
    public function onClear(OnClearEventArgs $args): void
    {
        $this->drop($args->getObjectManager());
        unset($this->failures[$args->getObjectManager()]);
    }

    public function takeFailure(EntityManagerInterface $entityManager): ?PublicCacheNotDroppedException
    {
        $failure = $this->failures[$entityManager] ?? null;
        unset($this->failures[$entityManager]);

        return $failure;
    }

    private function drop(EntityManagerInterface $entityManager): void
    {
        if (!isset($this->changed[$entityManager])) {
            return;
        }

        unset($this->changed[$entityManager]);

        try {
            $this->publicCacheInvalidator->invalidate();
        } catch (PublicCacheNotDroppedException $exception) {
            $this->failures[$entityManager] = $exception;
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
