<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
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
        if (!$entityManager->isOpen()) {
            // Before the work, which may do something that cannot be taken back.
            throw EntityManagerClosed::create();
        }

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
            $this->forgetEntities($outerLevel);

            throw $this->findCause($exception);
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
        if ($unitOfWork->isScheduledForInsert($entity)) {
            throw new ORMInvalidArgumentException('An entity that is not saved yet has no row to lock.');
        }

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
     * They hold what was rolled back, the next `flush()` must not save it. A worker needs an open entity
     * manager for its next message. An outer transaction must not get one: whoever catches the failure
     * inside it would go on without the changes that were lost here, and save the rest.
     */
    private function forgetEntities(int $outerLevel): void
    {
        $this->getEntityManager()->close();

        if (0 === $outerLevel) {
            $this->managerRegistry->resetManager();
        }
    }

    /**
     * When a `flush()` fails on a deadlock, Doctrine rolls back to a savepoint that is gone and throws that
     * failure instead. The caller decides by the first one whether to try again.
     */
    private function findCause(\Throwable $exception): \Throwable
    {
        if (!$exception instanceof DriverException) {
            return $exception;
        }

        for ($cause = $exception; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof RetryableException) {
                return $cause;
            }
        }

        return $exception;
    }

    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->managerRegistry->getManager();
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
