<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Batch;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Batch\BatchInterface;
use Pierotto\SymfonyCore\Infrastructure\Orm\Batch\DoctrineBatch;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

final class DoctrineBatchTest extends KernelTestCase
{
    private const string FAILURE = 'Article {id} could not be renamed.';

    private EntityManagerInterface $entityManager;

    private RecordingLogger $logger;

    private DoctrineBatch $batch;

    /** @var list<Ulid> */
    private array $ids = [];

    protected function setUp(): void
    {
        $registry = self::getContainer()->get('doctrine');
        \assert($registry instanceof ManagerRegistry);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        $this->logger = new RecordingLogger();
        $this->batch = new DoctrineBatch($registry, $this->logger);

        new SchemaTool($entityManager)->createSchema([$entityManager->getClassMetadata(Article::class)]);
        foreach (['First', 'Second', 'Third'] as $title) {
            $this->ids[] = $id = new Ulid();
            $entityManager->persist(new Article($id, $title));
        }
        $entityManager->flush();
        $entityManager->clear();
    }

    public function testAFailedFlushDoesNotStopTheOthers(): void
    {
        $result = $this->batch->run($this->ids, function (Ulid $id): void {
            $this->rename($id);
            if ($id === $this->ids[1]) {
                $this->entityManager->detach($this->find($id));
                $this->entityManager->persist(new Article($id, 'Duplicate'));
            }
            $this->entityManager->flush();
        }, self::FAILURE);

        self::assertSame([2, 1, null], [$result->done, $result->failed, $result->stoppedBy]);
        self::assertSame(['First renamed', 'Second', 'Third renamed'], $this->storedTitles());
        self::assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        self::assertSame(['error', self::FAILURE, (string) $this->ids[1]], [$level, $message, $context['id'] ?? null]);
        self::assertInstanceOf(UniqueConstraintViolationException::class, $context['exception'] ?? null);
    }

    public function testChangesOfAFailedRecordAreNotSavedWithTheNextOne(): void
    {
        $result = $this->batch->run($this->ids, function (Ulid $id): void {
            $this->rename($id);
            if ($id === $this->ids[0]) {
                throw new \LogicException('Refused');
            }
            $this->entityManager->flush();
        }, self::FAILURE);

        self::assertSame([2, 1], [$result->done, $result->failed]);
        self::assertSame(['First', 'Second renamed', 'Third renamed'], $this->storedTitles());
    }

    public function testChangesOfASkippedRecordAreNotSavedWithTheNextOne(): void
    {
        $result = $this->batch->run($this->ids, function (Ulid $id): int {
            self::assertSame([], $this->entityManager->getUnitOfWork()->getIdentityMap());
            $this->rename($id);
            if ($id === $this->ids[0]) {
                return 0;
            }
            $this->entityManager->flush();

            return 1;
        }, self::FAILURE);

        self::assertSame([2, 0], [$result->done, $result->failed]);
        self::assertSame(['First', 'Second renamed', 'Third renamed'], $this->storedTitles());
        self::assertSame([], $this->entityManager->getUnitOfWork()->getIdentityMap());
    }

    public function testATransactionLeftOpenByAFailedRecordDoesNotTakeInTheOthers(): void
    {
        $this->batch->run($this->ids, function (Ulid $id): void {
            $this->rename($id);
            if ($id === $this->ids[0]) {
                $this->entityManager->getConnection()->beginTransaction();
                $this->entityManager->getConnection()->beginTransaction();
                $this->entityManager->flush();

                throw new \LogicException('Refused');
            }
            $this->entityManager->flush();
        }, self::FAILURE);

        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertSame(['First', 'Second renamed', 'Third renamed'], $this->storedTitles());
    }

    public function testAFailedFlushTheWorkCaughtDoesNotStopTheOthers(): void
    {
        $result = $this->batch->run($this->ids, function (Ulid $id): int {
            $this->rename($id);
            if ($id === $this->ids[0]) {
                $this->entityManager->detach($this->find($id));
                $this->entityManager->persist(new Article($id, 'Duplicate'));
            }

            try {
                $this->entityManager->flush();
            } catch (UniqueConstraintViolationException) {
                return 0;
            }

            return 1;
        }, self::FAILURE);

        self::assertSame([2, 0], [$result->done, $result->failed]);
        self::assertSame(['First', 'Second renamed', 'Third renamed'], $this->storedTitles());
    }

    public function testATransactionTheWorkForgotToCommitIsAFailure(): void
    {
        $result = $this->batch->run($this->ids, function (Ulid $id): void {
            if ($id === $this->ids[0]) {
                $this->entityManager->getConnection()->beginTransaction();
            }
            $this->rename($id);
            $this->entityManager->flush();
        }, self::FAILURE);

        self::assertSame([2, 1], [$result->done, $result->failed]);
        self::assertSame(['error'], $this->logger->exceptionLevels);
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        self::assertSame(['First', 'Second renamed', 'Third renamed'], $this->storedTitles());
    }

    public function testAFailureKeepsAnOpenEntityManager(): void
    {
        $unitOfWork = $this->entityManager->getUnitOfWork();

        $this->batch->run($this->ids, static function (): void {
            throw new \LogicException('Refused');
        }, self::FAILURE);

        self::assertSame($unitOfWork, $this->entityManager->getUnitOfWork());
    }

    public function testStopsOnAGivenException(): void
    {
        $quotaExceeded = new \OverflowException('No quota left');

        $result = $this->batch->run($this->ids, function (Ulid $id) use ($quotaExceeded): void {
            $this->rename($id);
            if ($id === $this->ids[1]) {
                throw $quotaExceeded;
            }
            $this->entityManager->flush();
        }, self::FAILURE, \LengthException::class, \RuntimeException::class);

        self::assertSame([1, 0, $quotaExceeded], [$result->done, $result->failed, $result->stoppedBy]);
        self::assertSame(['warning'], \array_column($this->logger->records, 0));
        $this->entityManager->flush();
        self::assertSame(['First renamed', 'Second', 'Third'], $this->storedTitles());
    }

    public function testAddsUpWhatTheWorkReturns(): void
    {
        $result = $this->batch->run([3, 0, 4], static fn (int $count): int => $count, self::FAILURE);

        self::assertSame(7, $result->done);
    }

    #[DataProvider('ids')]
    public function testAcceptsAnyKindOfId(int|string|\Stringable $id, int|string $logged): void
    {
        $received = null;

        $this->batch->run([$id], static function (int|string|\Stringable $id) use (&$received): void {
            $received = $id;

            throw new \LogicException('Refused');
        }, self::FAILURE);

        self::assertSame($id, $received);
        self::assertSame($logged, $this->logger->records[0][2]['id'] ?? null);
    }

    /**
     * @return iterable<array{int|string|\Stringable, int|string}>
     */
    public static function ids(): iterable
    {
        yield [7, 7];
        yield ['order-7', 'order-7'];
        yield [Ulid::fromString('01ARZ3NDEKTSV4RRFFQ69G5FAV'), '01ARZ3NDEKTSV4RRFFQ69G5FAV'];
        yield [Uuid::fromString('0192d3a4-0000-7000-8000-000000000001'), '0192d3a4-0000-7000-8000-000000000001'];
    }

    public function testAnExceptionOfTheListGoesOn(): void
    {
        $ids = static function (): \Generator {
            yield 1;

            throw new \LogicException('The time is up.');
        };

        $this->expectExceptionMessage('The time is up.');

        $this->batch->run($ids(), static function (int $id): void {
        }, self::FAILURE);
    }

    public function testIsRegistered(): void
    {
        self::assertInstanceOf(DoctrineBatch::class, self::getContainer()->get('test.batch'));
        self::assertInstanceOf(BatchInterface::class, $this->batch);
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    private function rename(Ulid $id): void
    {
        $this->find($id)->title .= ' renamed';
    }

    private function find(Ulid $id): Article
    {
        $article = $this->entityManager->find(Article::class, $id);
        \assert($article instanceof Article);

        return $article;
    }

    /**
     * @return list<mixed>
     */
    private function storedTitles(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn('SELECT title FROM Article ORDER BY title');
    }
}
