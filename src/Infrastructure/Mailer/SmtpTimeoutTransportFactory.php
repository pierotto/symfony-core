<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Mailer;

use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;

final readonly class SmtpTimeoutTransportFactory implements TransportFactoryInterface
{
    public function __construct(private TransportFactoryInterface $transportFactory, private float $timeoutSeconds)
    {
    }

    public function create(Dsn $dsn): TransportInterface
    {
        $transport = $this->transportFactory->create($dsn);
        $stream = $transport instanceof SmtpTransport ? $transport->getStream() : null;

        // The stream is internal, but Symfony 8.1 offers no other way to set its timeout.
        // @phpstan-ignore instanceof.internalClass
        if ($stream instanceof SocketStream) {
            // @phpstan-ignore method.internalClass
            $stream->setTimeout($this->timeoutOf($dsn));
        }

        return $transport;
    }

    public function supports(Dsn $dsn): bool
    {
        return $this->transportFactory->supports($dsn);
    }

    /**
     * Symfony 8.1 and factories of third-party transports ignore the "timeout" of a DSN, so it is applied here.
     */
    private function timeoutOf(Dsn $dsn): float
    {
        $timeout = $dsn->getOption('timeout');

        if (null === $timeout) {
            return $this->timeoutSeconds;
        }

        if (!\is_numeric($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('The "timeout" option of a mailer DSN must be a positive number of seconds.');
        }

        return (float) $timeout;
    }
}
