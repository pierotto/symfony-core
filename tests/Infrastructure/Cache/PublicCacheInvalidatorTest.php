<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache;

use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicCacheInvalidator;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\BreakablePool;
use Pierotto\SymfonyCore\Tests\RecordingLogger;

final class PublicCacheInvalidatorTest extends TestCase
{
    private BreakablePool $pool;

    private RecordingLogger $logger;

    private PublicCacheInvalidator $invalidator;

    protected function setUp(): void
    {
        $this->pool = new BreakablePool();
        $this->logger = new RecordingLogger();
        $cache = new PublicPageCache($this->pool, $this->logger, 60);
        $cache->holdGeneration();
        $this->invalidator = new PublicCacheInvalidator($cache);
    }

    public function testDropsAtOnceWithoutAHold(): void
    {
        $this->invalidator->invalidate();

        self::assertTrue($this->isDropped());
    }

    public function testAHoldDropsAfterTheWorkAndReturnsItsResult(): void
    {
        $result = $this->invalidator->holdWhile(function (): string {
            $this->invalidator->invalidate();
            self::assertFalse($this->isDropped());

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertTrue($this->isDropped());
    }

    public function testAHoldWithoutAnEditKeepsTheCache(): void
    {
        $this->invalidator->holdWhile(static fn (): null => null);

        self::assertFalse($this->isDropped());
    }

    public function testAnInnerHoldLeavesTheCacheToTheOuterOne(): void
    {
        $this->invalidator->holdWhile(function (): void {
            $this->invalidator->holdWhile($this->invalidator->invalidate(...));
            self::assertFalse($this->isDropped());

            $this->invalidator->invalidate();
            self::assertFalse($this->isDropped());
        });

        self::assertTrue($this->isDropped());
    }

    public function testAFailedInnerHoldLeavesTheCacheToTheOuterOne(): void
    {
        $this->invalidator->holdWhile(function (): void {
            try {
                $this->invalidator->holdWhile(function (): never {
                    $this->invalidator->invalidate();

                    throw new \LogicException('Refused');
                });
            } catch (\LogicException) {
            }

            self::assertFalse($this->isDropped());
        });

        self::assertTrue($this->isDropped());
    }

    public function testFailedWorkDropsTheCacheAndEndsTheHold(): void
    {
        $failure = new \LogicException('Refused');

        self::assertSame($failure, $this->failureOf(function () use ($failure): never {
            $this->invalidator->invalidate();

            throw $failure;
        }));
        self::assertTrue($this->isDropped());

        $this->pool->get(PublicPageCache::GENERATION_KEY, static fn (): string => 'next');
        $this->invalidator->invalidate();
        self::assertTrue($this->isDropped());
    }

    public function testFailedWorkKeepsItsErrorWhenTheCacheStaysToo(): void
    {
        $this->pool->isBroken = true;
        $failure = new \LogicException('Refused');

        self::assertSame($failure, $this->failureOf(function () use ($failure): never {
            $this->invalidator->invalidate();

            throw $failure;
        }));
        self::assertSame(['error'], $this->logger->exceptionLevels);
    }

    public function testSuccessfulWorkReportsThatTheCacheStayed(): void
    {
        $this->pool->isBroken = true;

        self::assertInstanceOf(PublicCacheNotDroppedException::class, $this->failureOf($this->invalidator->invalidate(...)));
        self::assertSame(['error'], $this->logger->exceptionLevels);

        $this->pool->isBroken = false;
        $this->invalidator->invalidate();
        self::assertTrue($this->isDropped());
    }

    /**
     * @param \Closure(): mixed $work
     */
    private function failureOf(\Closure $work): ?\Throwable
    {
        try {
            $this->invalidator->holdWhile($work);
        } catch (\Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private function isDropped(): bool
    {
        return !$this->pool->hasItem(PublicPageCache::GENERATION_KEY);
    }
}
