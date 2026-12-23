<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture\ArticleRepository;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class NotFoundKernel extends TestKernel
{
    /**
     * @param list<array<string, mixed>> $frameworkConfigs
     */
    public function __construct(private readonly array $frameworkConfigs, private readonly bool $isCoreBundleFirst)
    {
        parent::__construct('not_found_' . \hash('xxh3', \serialize([$frameworkConfigs, $isCoreBundleFirst])), true);
    }

    public function registerBundles(): iterable
    {
        return $this->isCoreBundleFirst
            ? [new SymfonyCoreBundle(), new FrameworkBundle(), new DoctrineBundle()]
            : [new FrameworkBundle(), new DoctrineBundle(), new SymfonyCoreBundle()];
    }

    public function findArticle(): Response
    {
        $articles = $this->getContainer()->get(ArticleRepository::class);
        \assert($articles instanceof ArticleRepository);
        $articles->findOne('01JZ0000000000000000000000');

        return new Response();
    }

    public function throwSubclass(): never
    {
        throw new ArticleNotFoundException();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        parent::configureContainer($container);

        foreach ($this->frameworkConfigs as $config) {
            $container->extension('framework', $config);
        }
        $container->services()->set('logger', RecordingLogger::class)->public();
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('article', '/article')->controller('kernel::findArticle');
        $routes->add('subclass', '/subclass')->controller('kernel::throwSubclass');
    }
}
