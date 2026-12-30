<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\AfterCommitConnection;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\DoctrineAfterCommit;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\DoctrineTransaction;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction\Fixture\RecordingTask;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction\Fixture\Seat;
use Pierotto\SymfonyCore\Tests\RecordingLogger;

/**
 * What SQLite cannot show: another connection that sees only committed rows, savepoints lost in a deadlock.
 * Runs only with TEST_MARIADB_HOST, as in CI.
 */
final class MariaDbAfterCommitTest extends TestCase
{
    private EntityManager $entityManager;

    private DoctrineTransaction $transaction;

    private DoctrineAfterCommit $afterCommit;

    private RecordingLogger $logger;

    /**
     * A worker on a connection of its own.
     */
    private \mysqli $other;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;

    protected function setUp(): void
    {
        $host = \getenv('TEST_MARIADB_HOST');
        if (!\is_string($host) || '' === $host) {
            self::markTestSkipped('TEST_MARIADB_HOST is not set.');
        }

        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/Fixture'], true);
        $configuration->enableNativeLazyObjects(true);
        $this->entityManager = new EntityManager(DriverManager::getConnection([
            'driver' => 'pdo_mysql',
            'host' => $host,
            'user' => 'root',
            'password' => 'test',
            'dbname' => 'test',
            'charset' => 'utf8mb4',
            'wrapperClass' => AfterCommitConnection::class,
        ], $configuration), $configuration);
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
            fn (): EntityManager => $this->entityManager = new EntityManager($this->entityManager->getConnection(), $configuration),
        );
        $this->logger = new RecordingLogger();
        $this->transaction = new DoctrineTransaction($managerRegistry);
        $this->afterCommit = new DoctrineAfterCommit($managerRegistry, $this->logger);
        $this->other = new \mysqli($host, 'root', 'test', 'test');
        $this->calls = new \ArrayObject();
    }

    public function testAWorkerSeesTheChangeWhenTheTaskRuns(): void
    {
        $seen = [];

        $this->transaction->run(function () use (&$seen): void {
            $this->getSeat(1)->taken = 7;
            $this->entityManager->flush();
            $seen[] = $this->readElsewhere(1);
            $this->transaction->run(function () use (&$seen): void {
                $this->afterCommit->run(function () use (&$seen): void {
                    $seen[] = $this->readElsewhere(1);
                });
            });
        });

        self::assertSame(['0', '7'], $seen);
    }

    public function testATaskMaySaveInATransactionOfItsOwn(): void
    {
        $this->transaction->run(fn () => $this->afterCommit->run(function (): void {
            $seat = $this->getSeat(1);
            $this->transaction->run(function () use ($seat): void {
                ++$seat->taken;
                $this->transaction->run(fn () => ++$this->getSeat(2)->taken);
            }, $seat);
        }));

        self::assertSame([], $this->logger->records);
        self::assertSame(['1', '1'], [$this->readElsewhere(1), $this->readElsewhere(2)]);
    }

    public function testADeadlockDiscardsTheTasksOfAllLevels(): void
    {
        $first = $this->getSeat(1);
        $second = $this->getSeat(2);
        // The server gives up on the transaction that has changed fewer rows.
        $this->other->begin_transaction();
        $this->other->query('UPDATE seat SET taken = 5 WHERE id >= 2');

        try {
            $this->transaction->run(function () use ($first, $second): void {
                $this->add('outer');
                $this->transaction->run(function () use ($second): void {
                    $this->add('inner');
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
        $calls = $this->calls->getArrayCopy();
        \sort($calls);
        self::assertSame(['discard inner', 'discard outer'], $calls);

        $this->transaction->run(fn () => $this->add('next message'));
        self::assertSame('run next message', $this->calls[2]);
        self::assertCount(3, $this->calls);
    }

    public function testAConnectionLostInTheCommitNeitherRunsNorDiscards(): void
    {
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        $this->add('a');
        $id = $connection->fetchOne('SELECT CONNECTION_ID()');
        \assert(\is_int($id));
        $this->other->query('KILL ' . $id);

        try {
            $connection->commit();
            self::fail('The commit went through a killed connection.');
        } catch (DriverException) {
        }
        $connection->close();

        self::assertSame([], $this->calls->getArrayCopy());
    }

    private function add(string $name): void
    {
        $this->afterCommit->run(new RecordingTask($name, $this->calls));
    }

    private function getSeat(int $id): Seat
    {
        $seat = $this->entityManager->find(Seat::class, $id);
        \assert($seat instanceof Seat);

        return $seat;
    }

    private function readElsewhere(int $id): mixed
    {
        $result = $this->other->query('SELECT taken FROM seat WHERE id = ' . $id);
        \assert($result instanceof \mysqli_result);

        return $result->fetch_column();
    }
}
