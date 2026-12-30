<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Pierotto\SymfonyCore\Domain\Batch\BatchInterface;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Infrastructure\Sentry\SentryRequestData;
use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\ArticleRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CategoryRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\CoverRepository;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\TagRepository;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new DoctrineBundle(), new SymfonyCoreBundle()];
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///:memory:'],
            'orm' => ['mappings' => [
                'Repository' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__ . '/Infrastructure/Orm/Repository/Fixture',
                    'prefix' => __NAMESPACE__ . '\\Infrastructure\\Orm\\Repository\\Fixture',
                ],
                'Mapping' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__ . '/Infrastructure/Orm/Mapping/Fixture',
                    'prefix' => __NAMESPACE__ . '\\Infrastructure\\Orm\\Mapping\\Fixture',
                ],
                'EventListener' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__ . '/Infrastructure/Orm/EventListener/Fixture',
                    'prefix' => __NAMESPACE__ . '\\Infrastructure\\Orm\\EventListener\\Fixture',
                ],
            ]],
        ]);
        $container->extension('symfony_core', ['sentry' => ['hidden_fields' => ['login ticket'], 'hidden_digits' => ['account number']]]);
        $container->services()->set('logger', NullLogger::class);
        $container->services()->alias('test.sentry_request_data', SentryRequestData::class)->public();
        $container->services()->set(ArticleRepository::class)->autowire()->autoconfigure()->public();
        $container->services()->set(CategoryRepository::class)->autowire()->autoconfigure()->public();
        $container->services()->set(CoverRepository::class)->autowire()->autoconfigure()->public();
        $container->services()->set(TagRepository::class)->autowire()->autoconfigure()->public();
        $container->services()->alias('test.batch', BatchInterface::class)->public();
        $container->services()->alias('test.clock', ClockInterface::class)->public();
        $container->services()->alias('test.transaction', TransactionInterface::class)->public();
    }
}
