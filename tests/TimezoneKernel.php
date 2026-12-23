<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class TimezoneKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array{timezone?: string|null} $config
     */
    public function __construct(private readonly array $config, private readonly bool $isCoreBundleFirst = true)
    {
        parent::__construct('timezone_' . \hash('xxh3', \serialize([$config, $isCoreBundleFirst])), true);
    }

    public function registerBundles(): iterable
    {
        return $this->isCoreBundleFirst
            ? [new SymfonyCoreBundle(), new FrameworkBundle()]
            : [new FrameworkBundle(), new SymfonyCoreBundle()];
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        $container->extension('symfony_core', $this->config);
        $container->services()->set('logger', TimezoneLogger::class)->public();
        $container->services()->alias('test.clock', ClockInterface::class)->public();
    }
}
