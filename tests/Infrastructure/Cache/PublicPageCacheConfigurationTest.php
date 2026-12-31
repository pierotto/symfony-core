<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicCacheInvalidator;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageGenerationListener;
use Pierotto\SymfonyCore\Infrastructure\Orm\EventListener\PublicCacheFailureListener;
use Pierotto\SymfonyCore\Infrastructure\Orm\EventListener\PublicCacheListener;
use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

final class PublicPageCacheConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('disabled')]
    public function testRegistersNothingUnlessItIsTurnedOn(array $config): void
    {
        $container = $this->load($config);

        foreach ([PublicPageCache::class, PublicCacheInvalidator::class, PublicCacheInvalidatorInterface::class, PublicPageGenerationListener::class, PublicCacheListener::class, PublicCacheFailureListener::class] as $id) {
            self::assertFalse($container->has($id), $id);
            self::assertTrue($this->load(['public_page_cache' => true])->has($id), $id);
        }
        self::assertSame([], $container->findTaggedServiceIds('kernel.event_listener'));
        self::assertSame([], $container->findTaggedServiceIds('kernel.reset'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function disabled(): iterable
    {
        yield 'no configuration' => [[]];
        yield 'false' => [['public_page_cache' => false]];
        yield 'turned off with options' => [['public_page_cache' => ['enabled' => false, 'lifetime' => 60]]];
    }

    /**
     * @param array<string, mixed>|bool $config
     */
    #[DataProvider('enabled')]
    public function testPassesThePoolAndTheLifetime(array|bool $config, string $pool, int $lifetime): void
    {
        $arguments = $this->load(['public_page_cache' => $config])->getDefinition(PublicPageCache::class)->getArguments();

        self::assertEquals([new Reference($pool), new Reference('logger'), $lifetime], $arguments);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|bool, string, int}>
     */
    public static function enabled(): iterable
    {
        yield 'defaults' => [true, 'cache.app', 86400];
        yield 'own values' => [['pool' => 'cache.pages', 'lifetime' => 60], 'cache.pages', 60];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('invalid')]
    public function testRefusesAnInvalidValue(array $config): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('symfony_core.public_page_cache.' . \array_key_first($config));

        $this->load(['public_page_cache' => $config]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalid(): iterable
    {
        yield 'lifetime of zero' => [['lifetime' => 0]];
        yield 'empty pool' => [['pool' => '']];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', \sys_get_temp_dir());
        $extension = new SymfonyCoreBundle()->getContainerExtension();
        \assert(null !== $extension);
        $extension->load([$config], $container);

        return $container;
    }
}
