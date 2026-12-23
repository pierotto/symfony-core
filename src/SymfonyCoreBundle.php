<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore;

use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class SymfonyCoreBundle extends AbstractBundle
{
    private const string TIMEZONE_PARAMETER = 'symfony_core.timezone';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('timezone')
                    ->info('Default timezone of PHP, set when the kernel boots. Null keeps the one PHP already has.')
                    ->example('Europe/Prague')
                    ->defaultNull()
                ->end()
            ->end();
    }

    /**
     * An environment variable has no value until now, so this is also the only place that can check it.
     */
    public function boot(): void
    {
        $timezone = $this->container?->getParameter(self::TIMEZONE_PARAMETER);

        if (null === $timezone) {
            return;
        }

        // PHP reports an unknown timezone with a notice only, the exception replaces it.
        // @phpstan-ignore ddd.timezoneOutsideClock (this is where the configured timezone is applied)
        if (!\is_string($timezone) || !@\date_default_timezone_set($timezone)) {
            throw new InvalidConfigurationException(\sprintf('The value %s of "%s" is not a timezone identifier such as "Europe/Prague".', \json_encode($timezone, \JSON_UNESCAPED_SLASHES), self::TIMEZONE_PARAMETER));
        }
    }

    /**
     * Prepended, so any value the application sets wins.
     */
    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension('framework')) {
            return;
        }

        $builder->prependExtensionConfig('framework', ['exceptions' => [
            ...\array_fill_keys($this->configuredSubclasses($builder), []),
            EntityNotFoundException::class => ['log_level' => 'info', 'status_code' => 404],
        ]]);
    }

    /**
     * @param array{timezone: scalar|null} $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        if (null !== $config['timezone']) {
            $this->assertIsFirst($builder);
        }

        $container->parameters()->set(self::TIMEZONE_PARAMETER, $config['timezone']);
        $container->services()
            ->set(SystemClock::class)->args([service(PsrClockInterface::class)])
            ->alias(ClockInterface::class, SystemClock::class);
    }

    /**
     * Symfony uses the first entry an exception is an instance of, so subclasses the application
     * configured must stay ahead of their parent.
     *
     * @return list<string>
     */
    private function configuredSubclasses(ContainerBuilder $builder): array
    {
        $subclasses = [];
        $configs = $builder->getExtensionConfig('framework');
        foreach ([...\array_column($configs, 'exceptions'), ...\array_column($configs, 'exception')] as $exceptions) {
            foreach (\is_array($exceptions) ? $exceptions : [] as $key => $exception) {
                $class = \is_array($exception) ? $exception['class'] ?? $key : $key;
                if (\is_string($class) && \is_subclass_of($class, EntityNotFoundException::class)) {
                    $subclasses[] = $class;
                }
            }
        }

        return $subclasses;
    }

    private function assertIsFirst(ContainerBuilder $builder): void
    {
        $bundles = $builder->getParameter('kernel.bundles');
        \assert(\is_array($bundles));

        if (self::class === \array_first($bundles)) {
            return;
        }

        throw new InvalidConfigurationException(\sprintf('"%s" is set, so "%s" must be the first bundle in config/bundles.php. Bundles boot in that order and FrameworkBundle already creates loggers, which would keep the previous timezone of PHP.', self::TIMEZONE_PARAMETER, self::class));
    }
}
