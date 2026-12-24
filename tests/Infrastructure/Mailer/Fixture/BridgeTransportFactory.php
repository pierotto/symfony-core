<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Mailer\Fixture;

use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Creates its transport as the third-party bridges do, without reading the timeout.
 */
final class BridgeTransportFactory implements TransportFactoryInterface
{
    public function create(Dsn $dsn): TransportInterface
    {
        return new EsmtpTransport($dsn->getHost(), $dsn->getPort() ?? 25, false);
    }

    public function supports(Dsn $dsn): bool
    {
        return 'bridge+smtp' === $dsn->getScheme();
    }
}
