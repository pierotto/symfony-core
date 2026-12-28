<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Transaction;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Doctrine\ORM\ORMInvalidArgumentException;
use Doctrine\ORM\Tools\SchemaTool;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\Article;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Ulid;

final class DoctrineTransactionTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private TransactionInterface $transaction;

    private Article $article;

    protected function setUp(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        \assert($entityManager instanceof EntityManagerInterface);
        $this->entityManager = $entityManager;
        (new SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());

        $transaction = self::getContainer()->get('test.transaction');
        \assert($transaction instanceof TransactionInterface);
        $this->transaction = $transaction;

        $this->article = new Article(new Ulid(), 'First');
        $entityManager->persist($this->article);
        $entityManager->flush();
    }

    public function testSavesTheChangesAndReturnsTheResult(): void
    {
        $result = $this->transaction->run(function (): string {
            $this->article->title = 'Changed';

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertSame(['Changed'], $this->storedTitles());
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    public function testDecidesByTheStoredStateOfALockedEntity(): void
    {
        $this->store('Changed elsewhere');

        $seen = $this->transaction->run(fn (): string => $this->article->title, $this->article);

        self::assertSame('Changed elsewhere', $seen);
    }

    public function testReadsALockedReferenceThatWasNotLoadedYet(): void
    {
        $id = $this->article->id;
        $this->entityManager->clear();
        $reference = $this->entityManager->getReference(Article::class, $id);
        \assert($reference instanceof Article);

        $this->transaction->run(static function () use ($reference): void {
            $reference->title .= ' and changed';
        }, $reference);

        self::assertSame(['First and changed'], $this->storedTitles());
    }

    public function testRefusesALockedEntityDeletedMeanwhile(): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM Article');
        $ran = false;

        try {
            $this->transaction->run(static function () use (&$ran): void {
                $ran = true;
            }, $this->article);
            self::fail('The deleted entity was locked.');
        } catch (EntityNotFoundException) {
            self::assertFalse($ran);
            self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
        }
    }

    public function testRefusesToLockAnEntityDoctrineDoesNotManage(): void
    {
        $this->expectException(ORMInvalidArgumentException::class);

        $this->transaction->run(static fn (): null => null, new Article(new Ulid(), 'New'));
    }

    public function testSavesNothingWhenTheWorkFails(): void
    {
        $failure = new \LogicException('Refused');

        try {
            $this->transaction->run(function () use ($failure): void {
                $this->article->title = 'Changed';
                $this->entityManager->flush();

                throw $failure;
            });
        } catch (\LogicException $exception) {
            self::assertSame($failure, $exception);
        }

        $this->entityManager->flush();

        self::assertSame(['First'], $this->storedTitles());
        self::assertFalse($this->entityManager->contains($this->article));
    }

    public function testWorksAgainAfterAFailedFlush(): void
    {
        try {
            $this->transaction->run(function (): void {
                $this->entityManager->clear();
                $this->entityManager->persist(new Article($this->article->id, 'Duplicate'));
            });
            self::fail('The duplicate was saved.');
        } catch (UniqueConstraintViolationException) {
        }

        $this->transaction->run(function (): void {
            $this->entityManager->persist(new Article(new Ulid(), 'Second'));
        });

        self::assertSame(['First', 'Second'], $this->storedTitles());
    }

    public function testAFailedInnerRunFailsTheOuterOneToo(): void
    {
        try {
            $this->transaction->run(function (): void {
                $this->article->title = 'Changed, not flushed yet';

                try {
                    $this->transaction->run(static function (): void {
                        throw new \LogicException('Refused');
                    });
                } catch (\LogicException) {
                }
            });
            self::fail('The outer run lost its change and did not say so.');
        } catch (EntityManagerClosed) {
        }

        self::assertSame(['First'], $this->storedTitles());
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    public function testDoesNotStartTheWorkWithAClosedEntityManager(): void
    {
        $this->entityManager->close();
        $ran = false;

        try {
            $this->transaction->run(static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('The closed entity manager was accepted.');
        } catch (EntityManagerClosed) {
            self::assertFalse($ran);
        }
    }

    public function testASuccessfulInnerRunIsSavedWithTheOuterOne(): void
    {
        $this->transaction->run(function (): void {
            $this->article->title = 'Outer';
            $this->transaction->run(function (): void {
                $this->entityManager->persist(new Article(new Ulid(), 'Inner'));
            });
        });

        self::assertSame(['Inner', 'Outer'], $this->storedTitles());
    }

    public function testRefusesToLockAnEntityThatIsNotSavedYet(): void
    {
        $article = new Article(new Ulid(), 'New');
        $this->entityManager->persist($article);

        $this->expectException(ORMInvalidArgumentException::class);

        $this->transaction->run(static fn (): null => null, $article);
    }

    /**
     * What a deadlock does: the server ends the transaction together with the savepoint of the inner run.
     */
    public function testLeavesNoTransactionBehindWhenTheServerEndedIt(): void
    {
        $deadlock = new \RuntimeException('Deadlock');

        try {
            $this->transaction->run(function () use ($deadlock): void {
                $this->transaction->run(function () use ($deadlock): void {
                    $this->entityManager->getConnection()->executeStatement('ROLLBACK');

                    throw $deadlock;
                });
            });
        } catch (\RuntimeException $exception) {
            self::assertSame($deadlock, $exception);
        }

        self::assertSame(0, $this->entityManager->getConnection()->getTransactionNestingLevel());
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    private function store(string $title): void
    {
        $this->entityManager->getConnection()->executeStatement('UPDATE Article SET title = ?', [$title]);
    }

    /**
     * @return list<mixed>
     */
    private function storedTitles(): array
    {
        return $this->entityManager->getConnection()->fetchFirstColumn('SELECT title FROM Article ORDER BY title');
    }
}
