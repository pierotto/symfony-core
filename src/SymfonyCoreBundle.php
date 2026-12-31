<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore;

use Doctrine\ORM\Events;
use Pierotto\SymfonyCore\Domain\Batch\BatchInterface;
use Pierotto\SymfonyCore\Domain\Cache\PublicCacheInvalidatorInterface;
use Pierotto\SymfonyCore\Domain\Clock\ClockInterface;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitInterface;
use Pierotto\SymfonyCore\Domain\Transaction\TransactionInterface;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicCacheInvalidator;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageCache;
use Pierotto\SymfonyCore\Infrastructure\Cache\PublicPageGenerationListener;
use Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock;
use Pierotto\SymfonyCore\Infrastructure\Mailer\SmtpTimeoutPass;
use Pierotto\SymfonyCore\Infrastructure\Orm\Batch\DoctrineBatch;
use Pierotto\SymfonyCore\Infrastructure\Orm\EventListener\PublicCacheFailureListener;
use Pierotto\SymfonyCore\Infrastructure\Orm\EventListener\PublicCacheListener;
use Pierotto\SymfonyCore\Infrastructure\Orm\EventListener\TimestampListener;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\DoctrineAfterCommit;
use Pierotto\SymfonyCore\Infrastructure\Orm\Transaction\DoctrineTransaction;
use Pierotto\SymfonyCore\Infrastructure\Scheduler\MissedRunPass;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;
use Pierotto\SymfonyCore\Infrastructure\Sentry\SentryRequestData;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadsExtension;
use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @phpstan-import-type ProfileConfig from UploadProfile
 */
final class SymfonyCoreBundle extends AbstractBundle
{
    private const string TIMEZONE_PARAMETER = 'symfony_core.timezone';
    private const string SMTP_TIMEOUT_PARAMETER = 'symfony_core.smtp_timeout';
    private const string SCHEDULER_MAX_DELAY_PARAMETER = 'symfony_core.scheduler_max_delay';
    private const string UPLOADS_PARAMETER = 'symfony_core.uploads';

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('timezone')
                    ->info('Default timezone of PHP, set when the kernel boots. Null keeps the one PHP already has.')
                    ->example('Europe/Prague')
                    ->defaultNull()
                ->end()
                ->scalarNode('smtp_timeout')
                    ->info('Seconds SMTP waits for a connection and for each response, unless the DSN has its own timeout. Null keeps the default of Symfony.')
                    ->example('5')
                    ->defaultNull()
                ->end()
                ->scalarNode('scheduler_max_delay')
                    ->info('Seconds a scheduled task may be late, a later one is skipped. Null runs every missed task, as Symfony does.')
                    ->example('3600')
                    ->defaultNull()
                ->end()
                ->arrayNode('sentry')
                    ->info('For the service SentryRequestData, which adds the body of the request to an event in Sentry.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('hidden_fields')
                            ->info('Fields to hide in addition to passwords, tokens and keys. Whole words: "ticket" covers "loginTicket", "=code" only the whole name "code".')
                            ->example(['ticket', 'login code'])
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('hidden_digits')
                            ->info('Fields whose digits to hide in addition to a birth, personal and card number.')
                            ->example(['account number'])
                            ->scalarPrototype()->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('public_page_cache')
                    ->info('Cache of the data of public pages, dropped when an entity marked with InvalidatesPublicCacheInterface is saved.')
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('pool')
                            ->info('Service of the cache pool. All processes and servers of the application must share it.')
                            ->cannotBeEmpty()
                            ->defaultValue('cache.app')
                        ->end()
                        ->integerNode('lifetime')
                            ->info('Seconds after which an entry expires even without an edit.')
                            ->min(1)
                            ->defaultValue(86400)
                        ->end()
                    ->end()
                ->end()
                ->append(UploadsExtension::node())
            ->end();
    }

    public function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass(new SmtpTimeoutPass(self::SMTP_TIMEOUT_PARAMETER));
        // After the passes of the application, which may tag more commands.
        $container->addCompilerPass(new MissedRunPass(self::SCHEDULER_MAX_DELAY_PARAMETER), priority: -8);
    }

    /**
     * An environment variable has no value until now, so this is also the only place that can check it.
     */
    public function boot(): void
    {
        $this->applyTimezone();
        $this->assertValidSmtpTimeout();
        $this->assertValidSchedulerMaxDelay();
        $this->assertValidUploads();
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
     * @param array<mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var array{timezone: scalar|null, smtp_timeout: scalar|null, scheduler_max_delay: scalar|null, sentry: array{hidden_fields: list<string>, hidden_digits: list<string>}, public_page_cache: array{enabled: bool, pool: string, lifetime: int}, uploads: array<string, ProfileConfig>} $config */
        if (null !== $config['timezone']) {
            $this->assertIsFirst($builder);
        }

        $container->parameters()->set(self::TIMEZONE_PARAMETER, $config['timezone']);
        $container->parameters()->set(self::SMTP_TIMEOUT_PARAMETER, $config['smtp_timeout']);
        $container->parameters()->set(self::SCHEDULER_MAX_DELAY_PARAMETER, $config['scheduler_max_delay']);
        $container->parameters()->set(self::UPLOADS_PARAMETER, $config['uploads']);
        UploadsExtension::register($config['uploads'], $builder);
        $container->services()
            ->set(SystemClock::class)->args([service(PsrClockInterface::class)])
            ->alias(ClockInterface::class, SystemClock::class)
            ->set(DoctrineBatch::class)->args([service('doctrine'), service('logger')])
            ->alias(BatchInterface::class, DoctrineBatch::class)
            ->set(RequestDataMasker::class)->args([$config['sentry']['hidden_fields'], $config['sentry']['hidden_digits']])
            ->set(SentryRequestData::class)->args([service('request_stack'), service(RequestDataMasker::class)])
            ->set(DoctrineAfterCommit::class)->args([service('doctrine'), service('logger')])
            ->alias(AfterCommitInterface::class, DoctrineAfterCommit::class)
            ->set(DoctrineTransaction::class)->args([service('doctrine')])
            ->alias(TransactionInterface::class, DoctrineTransaction::class)
            ->set(TimestampListener::class)->args([service(ClockInterface::class)])
                ->tag('doctrine.event_listener', ['event' => Events::prePersist])
                ->tag('doctrine.event_listener', ['event' => Events::onFlush])
                ->tag('doctrine.event_listener', ['event' => Events::preUpdate]);

        if ($config['public_page_cache']['enabled']) {
            $this->registerPublicPageCache($config['public_page_cache']['pool'], $config['public_page_cache']['lifetime'], $container);
        }
    }

    private function registerPublicPageCache(string $pool, int $lifetime, ContainerConfigurator $container): void
    {
        $container->services()
            ->set(PublicPageCache::class)->args([service($pool), service('logger'), $lifetime])
                ->tag('kernel.reset', ['method' => 'reset'])
            ->set(PublicCacheInvalidator::class)->args([service(PublicPageCache::class)])
            ->alias(PublicCacheInvalidatorInterface::class, PublicCacheInvalidator::class)
            ->set(PublicPageGenerationListener::class)->args([service(PublicPageCache::class)])
                // Before the router, which may already load the entity of the page.
                ->tag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => 160])
            ->set(PublicCacheListener::class)->args([service(PublicCacheInvalidatorInterface::class)])
                // Last, other listeners may still change what is being saved.
                ->tag('doctrine.event_listener', ['event' => Events::onFlush, 'priority' => -1024])
                ->tag('doctrine.event_listener', ['event' => Events::postFlush, 'priority' => 1024])
                ->tag('doctrine.event_listener', ['event' => Events::onClear])
            ->set(PublicCacheFailureListener::class)->args([service(PublicCacheListener::class)])
                ->tag('doctrine.event_listener', ['event' => Events::postFlush, 'priority' => -1024]);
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

    private function applyTimezone(): void
    {
        $timezone = $this->container?->getParameter(self::TIMEZONE_PARAMETER);

        if (null === $timezone) {
            return;
        }

        // PHP reports an unknown timezone with a notice only, the exception replaces it.
        // @phpstan-ignore ddd.timezoneOutsideClock (this is where the configured timezone is applied)
        if (!\is_string($timezone) || !@\date_default_timezone_set($timezone)) {
            throw new InvalidConfigurationException(\sprintf('The value %s of "%s" is not a timezone identifier such as "Europe/Prague".', (string) \json_encode($timezone, \JSON_UNESCAPED_SLASHES), self::TIMEZONE_PARAMETER));
        }
    }

    private function assertValidSmtpTimeout(): void
    {
        $timeout = $this->container?->getParameter(self::SMTP_TIMEOUT_PARAMETER);

        if (null === $timeout || (\is_numeric($timeout) && $timeout > 0 && \is_finite((float) $timeout))) {
            return;
        }

        throw new InvalidConfigurationException(\sprintf('The value %s of "%s" is not a positive number of seconds.', \var_export($timeout, true), self::SMTP_TIMEOUT_PARAMETER));
    }

    private function assertValidSchedulerMaxDelay(): void
    {
        $maxDelay = $this->container?->getParameter(self::SCHEDULER_MAX_DELAY_PARAMETER);

        if (null === $maxDelay || (!\is_bool($maxDelay) && false !== \filter_var($maxDelay, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
            return;
        }

        throw new InvalidConfigurationException(\sprintf('The value %s of "%s" is not a positive whole number of seconds.', \var_export($maxDelay, true), self::SCHEDULER_MAX_DELAY_PARAMETER));
    }

    private function assertValidUploads(): void
    {
        /** @var array<string, ProfileConfig> $profiles */
        $profiles = $this->container?->getParameter(self::UPLOADS_PARAMETER) ?? [];

        foreach ($profiles as $name => $config) {
            UploadProfile::fromConfig($name, $config);
        }
    }
}
