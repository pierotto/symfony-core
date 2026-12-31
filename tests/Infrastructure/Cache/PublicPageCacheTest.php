<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture\BreakablePool;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

final class PublicPageCacheTest extends TestCase
{
    private const int LIFETIME = 60;

    private BreakablePool $pool;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->pool = new BreakablePool();
        $this->logger = new RecordingLogger();
    }

    public function testReadsAnEntryOnce(): void
    {
        self::assertSame('first', $this->request()->get('page', static fn (): string => 'first'));
        self::assertSame('first', $this->request()->get('page', static fn (): string => 'second'));
        self::assertSame('other', $this->request()->get('other page', static fn (): string => 'other'));
    }

    public function testAnEditDuringAReadIsNotOverwrittenByTheOldData(): void
    {
        $old = $this->request()->get('page', function (): string {
            $this->request()->clear();
            self::assertSame('new', $this->request()->get('page', static fn (): string => 'new'));

            return 'old';
        });

        self::assertSame('old', $old);
        self::assertSame('new', $this->request()->get('page', static fn (): string => 'read again'));
    }

    public function testARequestThatStartedBeforeAnEditStoresNothingForLaterOnes(): void
    {
        $request = $this->request();
        $request->holdGeneration();
        $this->request()->clear();

        self::assertSame('old', $request->get('page', static fn (): string => 'old'));
        self::assertSame('new', $this->request()->get('page', static fn (): string => 'new'));

        $request->reset();
        self::assertSame('new', $request->get('page', static fn (): string => 'read again'));
    }

    public function testARequestThatMadeAnEditStoresNothingForLaterOnes(): void
    {
        $request = $this->request();
        $request->clear();

        self::assertSame('from old entities', $request->get('page', static fn (): string => 'from old entities'));
        self::assertSame('new', $this->request()->get('page', static fn (): string => 'new'));
    }

    public function testAnEntryMayContainCharactersReservedInKeys(): void
    {
        $entries = ['{}()/\\@:', '%7B%7D', "\xFF", 'příliš žluťoučký', ''];
        foreach ($entries as $entry) {
            $this->request()->get($entry, static fn (): string => $entry);
        }

        foreach ($entries as $entry) {
            self::assertSame($entry, $this->request()->get($entry, static fn (): string => 'read again'));
        }
    }

    public function testAnEntryExpires(): void
    {
        $clock = new MockClock();
        $cache = new PublicPageCache(new ArrayAdapter(clock: $clock), $this->logger, self::LIFETIME);
        $cache->get('page', static fn (): string => 'old');

        $clock->sleep(self::LIFETIME - 1);
        self::assertSame('old', $cache->get('page', static fn (): string => 'too early'));

        $clock->sleep(2);
        self::assertSame('new', $cache->get('page', static fn (): string => 'new'));
    }

    #[DataProvider('failures')]
    public function testAFailedDropIsThrownAndLogged(?\Throwable $failure): void
    {
        $this->pool->isBroken = true;
        $this->pool->failure = $failure;

        try {
            $this->request()->clear();
            self::fail('The failure was not reported.');
        } catch (PublicCacheNotDroppedException $exception) {
            self::assertSame(self::LIFETIME, $exception->lifetime);
            self::assertSame($failure, $exception->getPrevious());
            self::assertSame(
                [['error', 'The cache of public pages could not be dropped, they may show old data.', ['lifetime' => self::LIFETIME, 'exception' => $exception]]],
                $this->logger->records,
            );
        }
    }

    public function testAFailedDropIsReportedEvenWhenItCannotBeLogged(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('error')->willThrowException(new \UnexpectedValueException('The log cannot be opened.'));
        $this->pool->isBroken = true;

        $this->expectException(PublicCacheNotDroppedException::class);

        new PublicPageCache($this->pool, $logger, self::LIFETIME)->clear();
    }

    /**
     * @return iterable<string, array{\Throwable|null}>
     */
    public static function failures(): iterable
    {
        yield 'the pool returns false' => [null];
        yield 'the pool throws' => [new \RuntimeException('The server is gone.')];
    }

    private function request(): PublicPageCache
    {
        return new PublicPageCache($this->pool, $this->logger, self::LIFETIME);
    }
}
