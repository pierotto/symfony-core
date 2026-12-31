<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\UnitOfWork;
use Pierotto\SymfonyCore\Domain\Cache\InvalidatesPublicCacheInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicCacheInvalidator;

/**
 * What is being saved is known only in onFlush, before the change is committed.
 */
final class PublicCacheListener
{
    private bool $isPublicContentChanged = false;

    public function __construct(private readonly PublicCacheInvalidator $publicCacheInvalidator)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // Never set back to false here: a listener of postFlush may flush again before this one is called.
        if ($this->changesPublicContent($args->getObjectManager()->getUnitOfWork())) {
            $this->isPublicContentChanged = true;
        }
    }

    public function postFlush(): void
    {
        if (!$this->isPublicContentChanged) {
            return;
        }

        $this->isPublicContentChanged = false;
        $this->publicCacheInvalidator->invalidate();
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
