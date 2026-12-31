<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture;

use Doctrine\ORM\Events;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class PublicPageCacheKernel extends TestKernel
{
    public const string POOL = 'test.pool';
    public const string EARLY_HOOK = 'test.early_flush_hook';

    public ?\Closure $beforeRouter = null;

    /**
     * @param array<string, mixed>|bool $config
     */
    public function __construct(private readonly array|bool $config = ['pool' => self::POOL])
    {
        parent::__construct('public_page_cache_' . \hash('xxh3', \serialize($config)), true);
    }

    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest() && null !== $this->beforeRouter) {
            ($this->beforeRouter)();
        }
    }

    public function show(Request $request): Response
    {
        return new Response($this->cache()->get('page', static fn (): string => $request->query->getString('title')));
    }

    public function embed(Request $request): Response
    {
        $this->editElsewhere();

        return $this->handle(Request::create('/show', parameters: ['title' => $request->query->getString('title')]), HttpKernelInterface::SUB_REQUEST);
    }

    public function editElsewhere(): void
    {
        $pool = $this->getContainer()->get(self::POOL);
        \assert($pool instanceof BreakablePool);
        new PublicPageCache($pool, new RecordingLogger(), 60)->clear();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);
        $container->extension('doctrine', ['orm' => ['mappings' => ['Cache' => [
            'type' => 'attribute',
            'is_bundle' => false,
            'dir' => __DIR__,
            'prefix' => __NAMESPACE__,
        ]]]]);
        $container->extension('symfony_core', ['public_page_cache' => $this->config]);
        $container->services()->set('logger', RecordingLogger::class)->public();
        $container->services()->set(self::POOL, BreakablePool::class)->public();
        $container->services()->set(FlushHook::class)->public()
            ->tag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => -1])
            ->tag('doctrine.event_listener', ['event' => Events::postFlush, 'priority' => -1]);
        $container->services()->set(self::EARLY_HOOK, FlushHook::class)->public()
            ->tag('doctrine.event_listener', ['event' => Events::postFlush, 'priority' => 1]);
        $container->services()->get('kernel')
            ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => 159]);

        $container->services()->alias('test.public_page_cache', PublicPageCache::class)->public();
        $container->services()->alias('test.public_cache_invalidator', PublicCacheInvalidatorInterface::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('show', '/show')->controller('kernel::show');
        $routes->add('embed', '/embed')->controller('kernel::embed');
    }

    private function cache(): PublicPageCache
    {
        $cache = $this->getContainer()->get('test.public_page_cache');
        \assert($cache instanceof PublicPageCache);

        return $cache;
    }
}
