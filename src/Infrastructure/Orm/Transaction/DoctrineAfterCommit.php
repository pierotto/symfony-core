<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Transaction;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitInterface;
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitTaskInterface;
use Psr\Log\LoggerInterface;

final readonly class DoctrineAfterCommit implements AfterCommitInterface
{
    public function __construct(
        private ManagerRegistry $managerRegistry,
        private LoggerInterface $logger,
    ) {
    }

    public function run(AfterCommitTaskInterface|\Closure $task, ?string $connection = null): void
    {
        $this->getConnection($connection)->addTask(new LoggedTask($task, $this->logger));
    }

    private function getConnection(?string $name): AfterCommitConnection
    {
        if (null === $name) {
            $entityManager = $this->managerRegistry->getManager();
            \assert($entityManager instanceof EntityManagerInterface);
            $connection = $entityManager->getConnection();
        } else {
            $connection = $this->managerRegistry->getConnection($name);
        }

        if (!$connection instanceof AfterCommitConnection) {
            throw new \LogicException(\sprintf('The connection does not know about work after a commit. Set "wrapper_class: %s" for it in doctrine.dbal.', AfterCommitConnection::class));
        }

        return $connection;
    }
}
