<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Cache;

use Pierotto\SymfonyCore\Domain\Exception\PublicCacheNotDroppedException;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Every key contains a random generation and an edit retires it. Deleting the entries instead would let
 * a request that read before the edit store its old data after it.
 */
final class PublicPageCache implements ResetInterface
{
    public const string GENERATION_KEY = 'public_page_cache.generation';

    private ?string $generation = null;

    public function __construct(
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        private readonly int $lifetime,
    ) {
    }

    /**
     * @template T
     *
     * @param callable(): T $read
     *
     * @return T
     */
    public function get(string $entry, callable $read): mixed
    {
        // An entry may contain a part of the URL with characters that Symfony reserves in keys.
        $key = self::GENERATION_KEY . '.' . $this->holdGeneration() . '.' . \rawurlencode($entry);

        return $this->cache->get($key, function (ItemInterface $item) use ($read): mixed {
            $item->expiresAfter($this->lifetime);

            return $read();
        });
    }

    /**
     * The generation stays the same until `reset()`: whatever the request stores, even after an edit made
     * elsewhere, may come from entities it loaded before that edit.
     */
    public function holdGeneration(): string
    {
        return $this->generation ??= $this->cache->get(self::GENERATION_KEY, self::newGeneration(...));
    }

    /**
     * @throws PublicCacheNotDroppedException
     */
    public function clear(): void
    {
        // Known to nobody else: the entities in memory may be older than an edit made elsewhere, so what
        // this process reads from now on must not get into the generation other requests share.
        $this->generation = self::newGeneration();

        $previous = null;
        try {
            if ($this->cache->delete(self::GENERATION_KEY)) {
                return;
            }
        } catch (\Throwable $previous) {
        }

        $exception = new PublicCacheNotDroppedException($this->lifetime, $previous);
        try {
            $this->logger->error('The cache of public pages could not be dropped, they may show old data.', ['lifetime' => $this->lifetime, 'exception' => $exception]);
        } catch (\Throwable) {
            // Whoever may not write to the cache often may not write to the log either.
        }

        throw $exception;
    }

    public function reset(): void
    {
        $this->generation = null;
    }

    private static function newGeneration(): string
    {
        return \bin2hex(\random_bytes(16));
    }
}
