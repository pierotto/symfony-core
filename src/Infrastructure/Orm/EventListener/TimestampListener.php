<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\CreatedAtInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\NotAnEdit;
use Pierotto\SymfonyCore\Domain\Timestamp\UpdatedAtInterface;

final readonly class TimestampListener
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        $entity = $args->getObject();

        if ($entity instanceof CreatedAtInterface) {
            $entity->setCreatedAt($this->clock->now());
        } elseif ($entity instanceof UpdatedAtInterface) {
            $entity->setUpdatedAt($this->clock->now());
        }
    }

    /**
     * Collections are not in the change set of preUpdate, which does not even run after clear().
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $entityManager = $args->getObjectManager();
        $unitOfWork = $entityManager->getUnitOfWork();

        foreach ([...$unitOfWork->getScheduledCollectionUpdates(), ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            $owner = $collection->getOwner();
            if (!$owner instanceof UpdatedAtInterface
                || !$collection->getMapping()->isManyToManyOwningSide()
                || $unitOfWork->isScheduledForInsert($owner)
                || UnitOfWork::STATE_MANAGED !== $unitOfWork->getEntityState($owner, UnitOfWork::STATE_DETACHED)) {
                continue;
            }

            $metadata = $entityManager->getClassMetadata($owner::class);
            if ($this->isEdit($metadata, $collection->getMapping()->fieldName)) {
                $owner->setUpdatedAt($this->clock->now());
                $unitOfWork->recomputeSingleEntityChangeSet($metadata, $owner);
            }
        }
    }

    /**
     * Doctrine computes the changes again after this event, so the value is saved. Fields do not wait
     * for onFlush, where the changes made by later listeners would be missed.
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof UpdatedAtInterface) {
            return;
        }

        $metadata = $args->getObjectManager()->getClassMetadata($entity::class);
        if (\array_any(\array_keys($args->getEntityChangeSet()), fn (string $field): bool => $this->isEdit($metadata, $field))) {
            $entity->setUpdatedAt($this->clock->now());
        }
    }

    /**
     * @param ClassMetadata<object> $metadata
     */
    private function isEdit(ClassMetadata $metadata, string $field): bool
    {
        // A column of an embedded object is "object.column".
        $property = \explode('.', $field)[0];

        // Reflection does not find a private property of a parent class.
        for ($class = $metadata->getReflectionClass(); false !== $class; $class = $class->getParentClass()) {
            if ($class->hasProperty($property)) {
                return [] === $class->getProperty($property)->getAttributes(NotAnEdit::class);
            }
        }

        return true;
    }
}
