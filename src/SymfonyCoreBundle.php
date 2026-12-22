<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class SymfonyCoreBundle extends AbstractBundle
{
    /**
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->services()
            ->set(SystemClock::class)->args([service(PsrClockInterface::class)])
            ->alias(ClockInterface::class, SystemClock::class);
    }
}
