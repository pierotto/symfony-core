<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Batch;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Domain\Batch\BatchInterface;
use Pierotto\SymfonyCore\Domain\Batch\BatchResult;
use Psr\Log\LoggerInterface;

final readonly class DoctrineBatch implements BatchInterface
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private LoggerInterface $logger,
    ) {
    }

    public function run(iterable $ids, \Closure $work, string $failureMessage, string ...$stopOn): BatchResult
    {
        $connection = $this->getEntityManager()->getConnection();
        $outerLevel = $connection->getTransactionNestingLevel();
        $done = 0;
        $failed = 0;

        foreach ($ids as $id) {
            try {
                $added = $work($id);
                if ($connection->getTransactionNestingLevel() > $outerLevel) {
                    throw new \LogicException('The work did not end its transaction.');
                }

                $done += \is_int($added) ? $added : 1;
            } catch (\Throwable $exception) {
                $context = ['id' => \is_int($id) ? $id : (string) $id, 'exception' => $exception];
                $this->rollBack($connection, $outerLevel);

                if ($this->isAnyOf($exception, $stopOn)) {
                    $this->logger->warning('The batch was stopped at {id}, the rest was left out.', $context);

                    return new BatchResult($done, $failed, $exception);
                }

                ++$failed;
                $this->logger->error($failureMessage, $context);
            } finally {
                $this->forgetEntities();
            }
        }

        return new BatchResult($done, $failed);
    }

    /**
     * A transaction the work left open would take in all the records after it and never be committed.
     */
    private function rollBack(Connection $connection, int $outerLevel): void
    {
        try {
            for ($level = $connection->getTransactionNestingLevel(); $level > $outerLevel; --$level) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            // The server has already ended it, the next query opens the connection again.
            $connection->close();
        }
    }

    /**
     * A new entity manager only instead of a closed one, it loses the filters the caller switched.
     */
    private function forgetEntities(): void
    {
        if (!$this->getEntityManager()->isOpen()) {
            $this->managerRegistry->resetManager();
        }

        $this->getEntityManager()->clear();
    }

    /**
     * @param array<class-string<\Throwable>> $classes
     */
    private function isAnyOf(\Throwable $exception, array $classes): bool
    {
        return \array_any($classes, static fn (string $class): bool => $exception instanceof $class);
    }

    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = $this->managerRegistry->getManager();
        \assert($entityManager instanceof EntityManagerInterface);

        return $entityManager;
    }
}
