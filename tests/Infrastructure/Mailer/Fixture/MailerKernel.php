<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Mailer\Fixture;

use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class MailerKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param list<array{smtp_timeout?: scalar|null}> $coreConfigs
     * @param array<string, mixed>|false|null $mailer
     */
    public function __construct(private readonly array $coreConfigs, private readonly array|false|null $mailer)
    {
        parent::__construct('mailer_' . \hash('xxh3', \serialize([$coreConfigs, $mailer])), true);
    }

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new SymfonyCoreBundle()];
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 4);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            ...null === $this->mailer ? [] : ['mailer' => $this->mailer],
        ]);
        foreach ($this->coreConfigs as $config) {
            $container->extension('symfony_core', $config);
        }
        $container->services()->set('logger', NullLogger::class);

        if (\is_array($this->mailer)) {
            $container->services()->set(BridgeTransportFactory::class)->tag('mailer.transport_factory');
            $container->services()->alias('test.transports', 'mailer.transports')->public();
        }
    }
}
