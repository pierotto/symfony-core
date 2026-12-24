<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture;

use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class UploadKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $config
     * @param class-string|null $consumer
     */
    public function __construct(private readonly array $config, private readonly ?string $consumer = null)
    {
        parent::__construct('upload_' . \hash('xxh3', \serialize([$config, $consumer])), true);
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
        $container->extension('framework', ['test' => true, 'secret' => 'test', 'http_method_override' => false]);
        $container->extension('symfony_core', $this->config);
        $container->services()->set('logger', NullLogger::class);

        if (null !== $this->consumer) {
            $container->services()->set($this->consumer)->autowire()->public();
        }
    }
}
