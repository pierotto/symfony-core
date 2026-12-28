<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\DoctrineTransaction;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction\Fixture\Seat;
use Pierotto\SymfonyCore\Tests\RecordingLogger;

/**
 * What SQLite cannot show, it has no row locks. Runs only with TEST_MARIADB_HOST, as in CI.
 */
final class MariaDbLockTest extends TestCase
{
    private const string PASSWORD = 'test';

    private const string DATABASE = 'test';

    private string $host;

    private RecordingLogger $logger;

    private EntityManager $entityManager;

    private DoctrineTransaction $transaction;

    /**
     * Another request, on a connection of its own.
     */
    private \mysqli $other;

    protected function setUp(): void
    {
        $host = \getenv('TEST_MARIADB_HOST');
        if (!\is_string($host) || '' === $host) {
            self::markTestSkipped('TEST_MARIADB_HOST is not set.');
        }

        $this->host = $host;
        $this->logger = new RecordingLogger();
        $this->entityManager = $this->createEntityManager();
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = [$this->entityManager->getClassMetadata(Seat::class)];
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        for ($id = 1; $id <= 50; ++$id) {
            $this->entityManager->persist(new Seat($id));
        }
        $this->entityManager->flush();

        $managerRegistry = self::createStub(ManagerRegistry::class);
        $managerRegistry->method('getManager')->willReturnCallback(fn (): EntityManager => $this->entityManager);
        $managerRegistry->method('resetManager')->willReturnCallback(
            fn (): EntityManager => $this->entityManager = new EntityManager($this->entityManager->getConnection(), $this->entityManager->getConfiguration()),
        );
        $this->transaction = new DoctrineTransaction($managerRegistry);
        $this->other = new \mysqli($host, 'root', self::PASSWORD, self::DATABASE);
    }

    public function testHoldsTheLockUntilTheWorkIsSaved(): void
    {
        $free = $this->transaction->run(fn (): array => $this->findRowsNobodyLocks(), $this->getSeat(1));

        self::assertSame([2], $free);
        self::assertSame([1, 2], $this->findRowsNobodyLocks());
    }

    public function testLocksInTheGivenOrder(): void
    {
        $this->transaction->run(static fn (): null => null, $this->getSeat(2), $this->getSeat(1));

        self::assertSame([2, 1], $this->findLockedIds());
    }

    /**
     * Doctrine rolls back to a savepoint the server has already dropped and throws that failure instead.
     */
    public function testThrowsTheDeadlockThatFailedTheFlushOfAnInnerRun(): void
    {
        $first = $this->getSeat(1);
        $second = $this->getSeat(2);
        // The server gives up on the transaction that has changed fewer rows.
        $this->other->begin_transaction();
        $this->other->query('UPDATE seat SET taken = 5 WHERE id >= 2');

        try {
            $this->transaction->run(function () use ($first, $second): void {
                $this->transaction->run(function () use ($second): void {
                    $this->other->query('UPDATE seat SET taken = 5 WHERE id = 1', \MYSQLI_ASYNC);
                    \usleep(300_000);
                    $second->taken = 1;
                }, $first);
            });
            self::fail('There was no deadlock.');
        } catch (DeadlockException) {
        }

        $this->other->reap_async_query();
        $this->other->commit();

        self::assertSame(0, $this->entityManager->getConnection()->getTransactionNestingLevel());
        $seat = $this->getSeat(1);
        $this->transaction->run(static function () use ($seat): void {
            ++$seat->taken;
        }, $seat);
        self::assertSame(6, $this->entityManager->getConnection()->fetchOne('SELECT taken FROM seat WHERE id = 1'));
    }

    private function getSeat(int $id): Seat
    {
        $seat = $this->entityManager->find(Seat::class, $id);
        \assert($seat instanceof Seat);

        return $seat;
    }

    /**
     * @return list<int>
     */
    private function findRowsNobodyLocks(): array
    {
        $this->other->begin_transaction();
        $result = $this->other->query('SELECT id FROM seat WHERE id IN (1, 2) ORDER BY id FOR UPDATE SKIP LOCKED');
        \assert($result instanceof \mysqli_result);
        $ids = [];
        while (\is_numeric($id = $result->fetch_column())) {
            $ids[] = (int) $id;
        }
        $this->other->rollback();

        return $ids;
    }

    /**
     * @return list<mixed>
     */
    private function findLockedIds(): array
    {
        $ids = [];
        foreach ($this->logger->records as [, , $context]) {
            $sql = $context['sql'] ?? null;
            $params = $context['params'] ?? null;
            if (\is_string($sql) && \is_array($params) && \str_contains($sql, 'FOR UPDATE')) {
                $ids[] = \array_first($params);
            }
        }

        return $ids;
    }

    private function createEntityManager(): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/Fixture'], true);
        $configuration->enableNativeLazyObjects(true);
        $configuration->setMiddlewares([new Middleware($this->logger)]);
        $connection = DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $this->host,
            'user' => 'root',
            'password' => self::PASSWORD,
            'dbname' => self::DATABASE,
            'charset' => 'utf8mb4',
        ], $configuration);

        return new EntityManager($connection, $configuration);
    }
}
