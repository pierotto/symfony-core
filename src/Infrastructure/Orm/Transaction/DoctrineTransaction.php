<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;

final readonly class DoctrineTransaction implements TransactionInterface
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
    ) {
    }

    public function run(\Closure $work, object ...$lock): mixed
    {
        $entityManager = $this->getEntityManager();
        $connection = $entityManager->getConnection();
        $outerLevel = $connection->getTransactionNestingLevel();

        try {
            $connection->beginTransaction();

            foreach ($lock as $entity) {
                $this->lock($entityManager, $entity);
            }

            $result = $work();
            // @phpstan-ignore ddd.flushOutsideUseCase (this is the flush of the use case that gave the work)
            $entityManager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            $this->rollBack($connection, $outerLevel);
            $this->forgetEntities();

            throw $exception;
        }
    }

    /**
     * Not `EntityManager::refresh()`: it does not notice that the row is gone and leaves the old state.
     */
    private function lock(EntityManagerInterface $entityManager, object $entity): void
    {
        if (!$entityManager->contains($entity)) {
            throw ORMInvalidArgumentException::entityNotManaged($entity);
        }

        $unitOfWork = $entityManager->getUnitOfWork();
        $metadata = $entityManager->getClassMetadata($entity::class);
        $locked = $unitOfWork->getEntityPersister($metadata->name)->load(
            \array_combine($metadata->getIdentifierFieldNames(), $unitOfWork->getEntityIdentifier($entity)),
            $entity,
            lockMode: LockMode::PESSIMISTIC_WRITE,
        );

        if (null === $locked) {
            throw new EntityNotFoundException('Entity not found.');
        }
    }

    /**
     * A deadlock ends the whole transaction on the server, savepoints included. Rolling back to one then
     * fails and DBAL would keep counting a transaction that no longer exists, in a worker until it
     * restarts. The next query opens a closed connection again.
     */
    private function rollBack(Connection $connection, int $outerLevel): void
    {
        try {
            if ($connection->getTransactionNestingLevel() > $outerLevel) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            // The caller needs the exception that caused the rollback, not this one.
        }

        if ($connection->getTransactionNestingLevel() > $outerLevel) {
            $connection->close();
        }
    }

    /**
     * They hold what was rolled back, the next `flush()` must not save it. Doctrine closes the entity
     * manager when a `flush()` fails, a worker needs a new one for its next message.
     */
    private function forgetEntities(): void
    {
        $entityManager = $this->getEntityManager();

        if ($entityManager->isOpen()) {
            $entityManager->clear();

            return;
        }

        $this->managerRegistry->resetManager();
    }

    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->managerRegistry->getManager();
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
