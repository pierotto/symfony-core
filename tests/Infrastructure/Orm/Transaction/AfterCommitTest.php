<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitInterface;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction\Fixture\AfterCommitKernel;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction\Fixture\RecordingTask;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

final class AfterCommitTest extends KernelTestCase
{
    private AfterCommitInterface $afterCommit;

    private TransactionInterface $transaction;

    private EntityManagerInterface $entityManager;

    private ManagerRegistry $managerRegistry;

    private Connection $connection;

    private RecordingLogger $logger;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;

    protected function setUp(): void
    {
        $afterCommit = self::getContainer()->get('test.after_commit');
        \assert($afterCommit instanceof AfterCommitInterface);
        $this->afterCommit = $afterCommit;
        $transaction = self::getContainer()->get('test.transaction');
        \assert($transaction instanceof TransactionInterface);
        $this->transaction = $transaction;
        $managerRegistry = self::getContainer()->get('doctrine');
        \assert($managerRegistry instanceof ManagerRegistry);
        $this->managerRegistry = $managerRegistry;
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $logger = self::getContainer()->get('logger');
        \assert($logger instanceof RecordingLogger);
        $this->logger = $logger;

        $this->connection = $entityManager->getConnection();
        $this->calls = new \ArrayObject();
        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(Article::class)]);
    }

    public function testRunsAtOnceOutsideATransaction(): void
    {
        $this->add('a');

        self::assertSame(['run a'], $this->calls->getArrayCopy());
    }

    public function testAcceptsAClosureThatReturnsAnObject(): void
    {
        $this->afterCommit->run(fn () => $this->record('closure'));

        self::assertSame(['closure'], $this->calls->getArrayCopy());
    }

    public function testRunsInOrderAfterTheCommit(): void
    {
        $this->connection->beginTransaction();
        $this->add('a');
        $this->afterCommit->run(fn () => $this->calls->append('closure'));
        $this->add('b');
        self::assertSame([], $this->calls->getArrayCopy());

        $this->connection->commit();
        self::assertSame(['run a', 'closure', 'run b'], $this->calls->getArrayCopy());

        $this->connection->transactional(static fn (): null => null);
        self::assertCount(3, $this->calls);
    }

    public function testDiscardsAfterARollback(): void
    {
        $this->connection->beginTransaction();
        $this->add('a');
        $this->afterCommit->run(fn () => $this->calls->append('closure'));
        $this->connection->rollBack();
        $this->connection->transactional(static fn (): null => null);

        self::assertSame(['discard a'], $this->calls->getArrayCopy());
    }

    public function testWaitsForTheOutermostCommit(): void
    {
        $this->connection->beginTransaction();
        $this->add('outer');
        $this->connection->beginTransaction();
        $this->connection->beginTransaction();
        $this->add('inner');
        $this->connection->commit();
        $this->connection->commit();
        $this->add('last');
        self::assertSame([], $this->calls->getArrayCopy());

        $this->connection->commit();
        self::assertSame(['run outer', 'run inner', 'run last'], $this->calls->getArrayCopy());
    }

    public function testAnInnerRollbackDiscardsOnlyWhatWasAddedInIt(): void
    {
        $this->connection->beginTransaction();
        $this->add('outer');
        $this->connection->beginTransaction();
        $this->add('inner');
        $this->connection->beginTransaction();
        $this->add('innermost, committed');
        $this->connection->commit();
        $this->connection->rollBack();
        self::assertSame(['discard inner', 'discard innermost, committed'], $this->calls->getArrayCopy());

        $this->connection->beginTransaction();
        $this->add('second inner');
        $this->connection->commit();
        $this->connection->commit();
        self::assertSame(['run outer', 'run second inner'], \array_slice($this->calls->getArrayCopy(), 2));
    }

    public function testARollbackKeepsWhatAnEarlierInnerTransactionCommitted(): void
    {
        $this->connection->beginTransaction();
        $this->connection->transactional(fn () => $this->add('committed'));
        $this->connection->beginTransaction();
        $this->add('rolled back');
        $this->connection->rollBack();
        $this->connection->commit();

        self::assertSame(['discard rolled back', 'run committed'], $this->calls->getArrayCopy());
    }

    public function testAnOuterRollbackDiscardsWhatAnInnerTransactionCommitted(): void
    {
        $this->connection->beginTransaction();
        $this->connection->transactional(fn () => $this->add('inner'));
        $this->connection->rollBack();

        self::assertSame(['discard inner'], $this->calls->getArrayCopy());
    }

    public function testAFailedTaskIsLoggedAndTheOthersRun(): void
    {
        $failure = new \RuntimeException('The queue is down.');

        $result = $this->transaction->run(function () use ($failure): string {
            $this->entityManager->persist(new Article(new Ulid(), 'Saved'));
            $this->add('a', $failure);
            $this->add('b');

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(['run a', 'run b'], $this->calls->getArrayCopy());
        self::assertSame(1, $this->countArticles());
        self::assertTrue($this->entityManager->isOpen());
        self::assertSame(
            [['error', 'Work after a commit failed, the change itself is saved.', ['task' => RecordingTask::class, 'exception' => $failure]]],
            \array_values(\array_filter($this->logger->records, static fn (array $record): bool => 'error' === $record[0])),
        );
    }

    public function testAFailureOutsideATransactionIsOnlyLoggedToo(): void
    {
        $this->add('a', new \RuntimeException('The queue is down.'));
        $this->add('b');

        self::assertSame(['run a', 'run b'], $this->calls->getArrayCopy());
        self::assertSame(['error'], $this->logger->exceptionLevels);
    }

    public function testAFailedDiscardDoesNotReplaceTheCauseOfTheRollback(): void
    {
        $refused = new \LogicException('Refused');

        try {
            $this->transaction->run(function () use ($refused): void {
                $this->add('a', new \RuntimeException('The disk is gone.'));
                $this->add('b');

                throw $refused;
            });
        } catch (\LogicException $exception) {
            self::assertSame($refused, $exception);
        }

        self::assertSame(['discard a', 'discard b'], $this->calls->getArrayCopy());
        self::assertSame(['error'], $this->logger->exceptionLevels);
    }

    public function testACommitOnAnotherConnectionRunsNothing(): void
    {
        $other = $this->managerRegistry->getConnection('other');
        \assert($other instanceof Connection);
        $this->connection->beginTransaction();
        $other->beginTransaction();
        $this->add('default');
        $this->add('other', connection: 'other');

        $other->commit();
        self::assertSame(['run other'], $this->calls->getArrayCopy());

        $other->transactional(static fn (): null => null);
        $other->beginTransaction();
        $other->rollBack();
        $this->connection->commit();
        self::assertSame(['run other', 'run default'], $this->calls->getArrayCopy());
    }

    public function testTheTransactionIsOverWhenATaskRuns(): void
    {
        $this->transaction->run(function (): void {
            $this->afterCommit->run(function (): void {
                self::assertFalse($this->connection->isTransactionActive());
                $this->transaction->run(function (): void {
                    $this->entityManager->persist(new Article(new Ulid(), 'From a task'));
                    $this->add('nested');
                });
                $this->calls->append('saved');
            });
            $this->add('next');
        });

        self::assertSame([], $this->logger->exceptionLevels);
        self::assertSame(['run nested', 'saved', 'run next'], $this->calls->getArrayCopy());
        self::assertSame(1, $this->countArticles());
    }

    public function testACommitWithAnUnknownResultNeitherRunsNorDiscards(): void
    {
        $this->connection->beginTransaction();
        $this->add('a');
        $this->connection->executeStatement('ROLLBACK');

        try {
            $this->connection->commit();
            self::fail('There was nothing to commit.');
        } catch (DbalException|\PDOException) {
        }
        $this->connection->close();

        self::assertSame([], $this->calls->getArrayCopy());
    }

    public function testARefusedCommitWaitsForTheRollback(): void
    {
        $this->connection->beginTransaction();
        $this->add('a');
        $this->connection->setRollbackOnly();

        try {
            $this->connection->commit();
            self::fail('A rollback-only transaction was committed.');
        } catch (DbalException) {
        }
        self::assertSame([], $this->calls->getArrayCopy());

        $this->connection->rollBack();
        self::assertSame(['discard a'], $this->calls->getArrayCopy());
    }

    public function testNothingIsLeftForTheNextMessageAfterTheConnectionIsClosed(): void
    {
        $this->connection->beginTransaction();
        $this->add('a');
        $this->connection->close();
        self::assertSame(['discard a'], $this->calls->getArrayCopy());

        $this->connection->transactional(static fn (): null => null);
        self::assertCount(1, $this->calls);
    }

    public function testRefusesAConnectionWithoutTheWrapper(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('wrapper_class');

        $this->add('a', connection: 'plain');
    }

    protected static function getKernelClass(): string
    {
        return AfterCommitKernel::class;
    }

    private function add(string $name, ?\Throwable $failure = null, ?string $connection = null): void
    {
        $this->afterCommit->run(new RecordingTask($name, $this->calls, $failure), $connection);
    }

    /**
     * @return \ArrayObject<int, string>
     */
    private function record(string $call): \ArrayObject
    {
        $this->calls->append($call);

        return $this->calls;
    }

    private function countArticles(): mixed
    {
        return $this->connection->fetchOne('SELECT COUNT(*) FROM Article');
    }
}
