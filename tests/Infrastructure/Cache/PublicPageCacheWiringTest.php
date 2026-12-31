<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\BreakablePool;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\FlushHook;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\InternalNote;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\PublicPage;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\PublicPageCacheKernel;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\Service\ResetInterface;

final class PublicPageCacheWiringTest extends KernelTestCase
{
    private PublicPageCacheKernel $pageKernel;

    private EntityManagerInterface $entityManager;

    private PublicCacheInvalidatorInterface $invalidator;

    private TransactionInterface $transaction;

    private BreakablePool $pool;

    private FlushHook $flushHook;

    private PublicPage $page;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        \assert($kernel instanceof PublicPageCacheKernel);
        $this->pageKernel = $kernel;
        $this->entityManager = $this->service(EntityManagerInterface::class, EntityManagerInterface::class);
        $this->invalidator = $this->service('test.public_cache_invalidator', PublicCacheInvalidatorInterface::class);
        $this->transaction = $this->service('test.transaction', TransactionInterface::class);
        $this->pool = $this->service(PublicPageCacheKernel::POOL, BreakablePool::class);
        $this->flushHook = $this->service(FlushHook::class, FlushHook::class);

        new SchemaTool($this->entityManager)->createSchema([
            $this->entityManager->getClassMetadata(PublicPage::class),
            $this->entityManager->getClassMetadata(InternalNote::class),
        ]);
        $this->page = new PublicPage();
        $this->page->notes->add(new InternalNote());
        $this->entityManager->persist($this->page->notes[0] ?? new InternalNote());
        $this->entityManager->persist($this->page);
        $this->entityManager->flush();
        $this->startGeneration();
    }

    /**
     * @param \Closure(EntityManagerInterface, PublicPage): void $change
     */
    #[DataProvider('publicChanges')]
    public function testSavingAPublicChangeDropsTheCache(\Closure $change): void
    {
        $change($this->entityManager, $this->page);
        self::assertFalse($this->isDropped());

        $this->entityManager->flush();

        self::assertTrue($this->isDropped());
    }

    /**
     * @return iterable<string, array{\Closure(EntityManagerInterface, PublicPage): void}>
     */
    public static function publicChanges(): iterable
    {
        yield 'new entity' => [static function (EntityManagerInterface $entityManager): void {
            $entityManager->persist(new PublicPage());
        }];
        yield 'edited entity' => [static function (EntityManagerInterface $entityManager, PublicPage $page): void {
            $page->title = 'Changed';
        }];
        yield 'deleted entity' => [static function (EntityManagerInterface $entityManager, PublicPage $page): void {
            $entityManager->remove($page);
        }];
        yield 'item added to a collection' => [static function (EntityManagerInterface $entityManager, PublicPage $page): void {
            $note = new InternalNote();
            $entityManager->persist($note);
            $page->notes->add($note);
        }];
        yield 'emptied collection' => [static function (EntityManagerInterface $entityManager, PublicPage $page): void {
            $page->notes->clear();
        }];
    }

    public function testSavingAnotherEntityKeepsTheCache(): void
    {
        $this->entityManager->persist(new InternalNote());
        $this->entityManager->flush();

        self::assertFalse($this->isDropped());
    }

    public function testTheCacheIsDroppedAfterTheCommit(): void
    {
        $this->invalidator->holdWhile(fn () => $this->transaction->run(function (): void {
            $this->page->title = 'Changed';
            $this->entityManager->flush();
            self::assertFalse($this->isDropped());
        }));

        self::assertTrue($this->isDropped());
    }

    public function testARollbackKeepsItsErrorWhenTheCacheStaysToo(): void
    {
        $this->pool->isBroken = true;
        $failure = new \LogicException('Refused');

        try {
            $this->invalidator->holdWhile(fn () => $this->transaction->run(function () use ($failure): never {
                $this->page->title = 'Changed';
                $this->entityManager->flush();

                throw $failure;
            }));
        } catch (\Throwable $exception) {
            self::assertSame($failure, $exception);
        }

        self::assertSame('First', $this->storedTitle());
        self::assertSame(['error'], $this->service('logger', RecordingLogger::class)->exceptionLevels);
    }

    public function testAFailedDropAfterAFlushStopsNoOtherListener(): void
    {
        $this->pool->isBroken = true;
        $calls = 0;
        $this->flushHook->postFlush = static function () use (&$calls): void {
            ++$calls;
        };
        $this->page->title = 'Changed';

        $this->flushWithAFailedDrop();

        self::assertSame('Changed', $this->storedTitle());
        self::assertSame(1, $calls);
    }

    public function testAFlushAfterAFailedDropKeepsAReplacedCollection(): void
    {
        $this->pool->isBroken = true;
        $note = new InternalNote();
        $this->entityManager->persist($note);
        $this->page->notes->clear();
        $this->page->notes->add($note);
        $this->flushWithAFailedDrop();
        $this->pool->isBroken = false;

        $this->entityManager->persist(new InternalNote());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $page = $this->entityManager->find(PublicPage::class, $this->page->id);
        self::assertSame([$note->id], $page?->notes->map(static fn (InternalNote $stored): ?int => $stored->id)->getValues());
    }

    public function testAFailureOfAnotherListenerDoesNotKeepTheCache(): void
    {
        $failure = new \RuntimeException('The broker is down.');
        $this->service(PublicPageCacheKernel::EARLY_HOOK, FlushHook::class)->postFlush = static fn () => throw $failure;
        $this->page->title = 'Changed';

        self::assertSame($failure, $this->failureOfFlush());
        self::assertSame('Changed', $this->storedTitle());
        self::assertTrue($this->isDropped());
    }

    public function testAChangeMadeByAnotherListenerDropsTheCache(): void
    {
        $this->flushHook->onFlush = function (): void {
            $this->page->title = 'Changed';
            $this->entityManager->getUnitOfWork()->recomputeSingleEntityChangeSet($this->entityManager->getClassMetadata(PublicPage::class), $this->page);
        };
        $this->entityManager->persist(new InternalNote());
        $this->entityManager->flush();

        self::assertSame('Changed', $this->storedTitle());
        self::assertTrue($this->isDropped());
    }

    public function testAnotherEntityManagerInTheMiddleOfAFlushDoesNotDropTheCache(): void
    {
        $other = $this->otherEntityManager();
        $dropped = null;
        $this->entityManager->getEventManager()->addEventListener(Events::postUpdate, new class(function () use ($other, &$dropped): void {
            $other->flush();
            $other->clear();
            $dropped = $this->isDropped();
        }) {
            public function __construct(private readonly \Closure $hook)
            {
            }

            public function postUpdate(): void
            {
                ($this->hook)();
            }
        });
        $this->page->title = 'Changed';
        $this->entityManager->flush();

        self::assertFalse($dropped);
        self::assertTrue($this->isDropped());
    }

    public function testAFailedDropIsNotReportedByAnotherEntityManager(): void
    {
        $other = $this->otherEntityManager();
        $this->pool->isBroken = true;
        $this->flushHook->postFlush = function () use ($other): void {
            $this->flushHook->postFlush = null;
            $other->flush();
            $other->clear();
        };
        $this->page->title = 'Changed';

        $this->flushWithAFailedDrop();

        self::assertFalse($this->entityManager->contains($this->page));
    }

    #[DataProvider('statesOfThePool')]
    public function testAFailedFlushDropsTheCacheAndKeepsItsError(bool $isBroken): void
    {
        $this->pool->isBroken = $isBroken;
        $this->entityManager->getConnection()->executeStatement('ALTER TABLE PublicPage RENAME TO Missing');
        $this->page->title = 'Changed';

        self::assertInstanceOf(TableNotFoundException::class, $this->failureOfFlush());
        self::assertSame(!$isBroken, $this->isDropped());
        self::assertSame($isBroken ? ['error'] : [], $this->service('logger', RecordingLogger::class)->exceptionLevels);

        $this->service('doctrine', ManagerRegistry::class)->resetManager();
        self::assertNull($this->failureOfFlush());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function statesOfThePool(): iterable
    {
        yield 'the pool works' => [false];
        yield 'the pool is broken too' => [true];
    }

    public function testTheGenerationIsHeldBeforeAnythingReadsForTheRequest(): void
    {
        $this->pageKernel->beforeRouter = $this->pageKernel->editElsewhere(...);
        self::assertSame('old', $this->request('/show?title=old'));

        $this->pageKernel->beforeRouter = null;
        self::assertSame('new', $this->request('/show?title=new'));
        self::assertSame('new', $this->request('/show?title=read+again'));
    }

    public function testASubrequestKeepsTheGenerationOfTheMainRequest(): void
    {
        self::assertSame('old', $this->request('/embed?title=old'));
        self::assertSame('new', $this->request('/show?title=new'));
    }

    public function testARequestAfterAnEditInTheSameProcessFillsTheSharedCache(): void
    {
        $this->page->title = 'Changed';
        $this->entityManager->flush();

        self::assertSame('new', $this->request('/show?title=new'));
        self::assertSame('new', $this->request('/show?title=read+again'));
    }

    public function testTheGenerationEndsWithTheResetOfServices(): void
    {
        $cache = $this->service('test.public_page_cache', PublicPageCache::class);
        $cache->holdGeneration();
        $this->pageKernel->editElsewhere();
        self::assertSame('old', $cache->get('page', static fn (): string => 'old'));

        $this->service('services_resetter', ResetInterface::class)->reset();

        self::assertSame('new', $cache->get('page', static fn (): string => 'new'));
    }

    /**
     * @param array<mixed> $options
     */
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new PublicPageCacheKernel();
    }

    private function otherEntityManager(): EntityManager
    {
        $eventManager = $this->entityManager->getEventManager();
        \assert($eventManager instanceof EventManager);

        return new EntityManager($this->entityManager->getConnection(), $this->entityManager->getConfiguration(), $eventManager);
    }

    private function flushWithAFailedDrop(): void
    {
        self::assertInstanceOf(PublicCacheNotDroppedException::class, $this->failureOfFlush());
    }

    private function failureOfFlush(): ?\Throwable
    {
        try {
            $this->entityManager->flush();
        } catch (\Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private function request(string $uri): string
    {
        return (string) $this->pageKernel->handle(Request::create($uri))->getContent();
    }

    private function startGeneration(): void
    {
        $cache = $this->service('test.public_page_cache', PublicPageCache::class);
        $cache->reset();
        $cache->holdGeneration();
    }

    private function isDropped(): bool
    {
        return !$this->pool->hasItem(PublicPageCache::GENERATION_KEY);
    }

    private function storedTitle(): mixed
    {
        return $this->entityManager->getConnection()->fetchOne('SELECT title FROM PublicPage');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = self::getContainer()->get($id);
        \assert($service instanceof $class);

        return $service;
    }
}
