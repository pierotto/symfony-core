<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Mailer;

use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

/**
 * Third-party transports have their own SMTP factories, so every factory is decorated.
 */
final readonly class SmtpTimeoutPass implements CompilerPassInterface
{
    private const string FACTORY_TAG = 'mailer.transport_factory';

    public function __construct(private string $parameter)
    {
    }

    public function process(ContainerBuilder $container): void
    {
        if (null === $container->getParameter($this->parameter)) {
            return;
        }

        if (!$container->has('mailer.transport_factory.smtp')) {
            throw new InvalidConfigurationException(\sprintf('"%s" is set, but %s Set it to null in an environment that sends no e-mail.', $this->parameter, \interface_exists(TransportFactoryInterface::class) ? '"framework.mailer" is not enabled.' : 'the mailer is not installed. Run "composer require symfony/mailer".'));
        }

        foreach (\array_keys($container->findTaggedServiceIds(self::FACTORY_TAG)) as $id) {
            // The factory under a decorator of the application is decorated already.
            if (null !== $container->getDefinition($id)->getDecoratedService()) {
                continue;
            }

            $container->register('symfony_core.smtp_timeout.' . $id, SmtpTimeoutTransportFactory::class)
                ->setDecoratedService($id)
                ->addArgument(new Reference('.inner'))
                ->addArgument('%' . $this->parameter . '%');
        }
    }
}
