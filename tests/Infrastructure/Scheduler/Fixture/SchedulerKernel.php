<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture;

use Pierotto\SymfonyCore\SymfonyCoreBundle;
use Pierotto\SymfonyCore\Tests\RecordingLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;

final class SchedulerKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array{scheduler_max_delay?: scalar|null} $coreConfig
     */
    public function __construct(
        private readonly array $coreConfig,
        private readonly bool $isSchedulerEnabled = true,
        private readonly bool $isCoreBundleFirst = true,
    ) {
        parent::__construct('scheduler_' . \hash('xxh3', \serialize([$coreConfig, $isSchedulerEnabled, $isCoreBundleFirst])), true);
    }

    public function registerBundles(): iterable
    {
        $bundles = [new SymfonyCoreBundle(), new FrameworkBundle()];

        return $this->isCoreBundleFirst ? $bundles : \array_reverse($bundles);
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 4);
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
                if ($container->has('late_command')) {
                    $container->getDefinition('late_command')->addTag('console.command', ['command' => 'app:tagged-late']);
                }
            }
        });
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'test' => true,
            'secret' => 'test',
            'http_method_override' => false,
            'messenger' => $this->isSchedulerEnabled ? [
                'failure_transport' => 'failed',
                'transports' => [
                    // Serialized as in a real queue, some stamps do not survive it.
                    'async' => ['dsn' => 'in-memory://?serialize=true', 'retry_strategy' => ['max_retries' => 0]],
                    'failed' => 'in-memory://?serialize=true',
                ],
            ] : ['enabled' => false],
            'scheduler' => ['enabled' => $this->isSchedulerEnabled],
        ]);
        $container->extension('symfony_core', $this->coreConfig);

        $services = $container->services();
        $services->set('logger', RecordingLogger::class)->public();
        if (!$this->isSchedulerEnabled) {
            return;
        }

        $services->defaults()->autowire()->autoconfigure();
        $services->set(RunRecorder::class)->public();
        foreach (['default', 'relayed'] as $schedule) {
            $services->set('schedule.' . $schedule, StatefulSchedule::class)->tag('scheduler.schedule_provider', ['name' => $schedule]);
        }
        $services->set(SkippedCommand::class);
        $services->set(CaughtUpCommand::class);
        $services->set(CaughtUpMethodCommand::class);
        $services->set(SkippedService::class);
        $services->set(CaughtUpService::class);
        $services->set(TaggedCommand::class)->tag('console.command', ['command' => 'app:tagged']);
        $services->set('late_command', TaggedCommand::class);
        $services->set(RelayedService::class)->public();
        $services->alias('test.receivers', 'messenger.receiver_locator')->public();
        $services->alias('test.message_bus', 'messenger.default_bus')->public();
    }
}
