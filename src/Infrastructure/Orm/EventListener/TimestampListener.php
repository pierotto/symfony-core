<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\PersistentCollection;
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

        // An item removed and added again changes nothing.
        $changedCollections = \array_filter(
            $unitOfWork->getScheduledCollectionUpdates(),
            static fn (PersistentCollection $collection): bool => [] !== $collection->getInsertDiff() || [] !== $collection->getDeleteDiff(),
        );

        foreach ([...$changedCollections, ...$unitOfWork->getScheduledCollectionDeletions()] as $collection) {
            $owner = $collection->getOwner();
            if (!$owner instanceof UpdatedAtInterface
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
        // The rows of any other collection belong to its items.
        if ($metadata->isCollectionValuedAssociation($field) && !$metadata->getAssociationMapping($field)->isManyToManyOwningSide()) {
            return false;
        }

        // A column of an embedded object is "object.column".
        $class = $metadata->getReflectionClass();
        $path = [];
        foreach (\explode('.', $field) as $property) {
            if ($this->isMarked($class, $property)) {
                return false;
            }

            $path[] = $property;
            $embeddedClass = $metadata->embeddedClasses[\implode('.', $path)]->class ?? null;
            if (null === $embeddedClass) {
                break;
            }

            $class = new \ReflectionClass($embeddedClass);
        }

        return true;
    }

    /**
     * @param \ReflectionClass<covariant object> $class
     */
    private function isMarked(\ReflectionClass $class, string $property): bool
    {
        // Reflection does not find a private property of a parent class.
        for (; false !== $class; $class = $class->getParentClass()) {
            if ($class->hasProperty($property)) {
                return [] !== $class->getProperty($property)->getAttributes(NotAnEdit::class);
            }
        }

        return false;
    }
}
