<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\BreakablePool;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\InternalNote;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\PostFlushRecorder;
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
        $recorder = $this->service(PostFlushRecorder::class, PostFlushRecorder::class);
        $calls = $recorder->calls;
        $this->page->title = 'Changed';

        try {
            $this->entityManager->flush();
            self::fail('The failure was not reported.');
        } catch (PublicCacheNotDroppedException) {
        }

        self::assertSame('Changed', $this->storedTitle());
        self::assertSame($calls + 1, $recorder->calls);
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
