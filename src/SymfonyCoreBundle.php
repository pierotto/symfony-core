<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore;

use Pierotto\SymfonyCore\Clock\Clock;
use Pierotto\SymfonyCore\Clock\ClockInterface;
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
            ->set(Clock::class)->args([service(PsrClockInterface::class)])
            ->alias(ClockInterface::class, Clock::class);
    }
}
