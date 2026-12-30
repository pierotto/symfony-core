<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\RateLimit;

final class ClientKey
{
    private const string UNKNOWN = 'unknown';

    private const string MAPPED_IPV4_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xFF\xFF";

    /**
     * Who a limit by IP address counts as one client: an IPv4 address, or the whole /64 network of an
     * IPv6 one, because a client can use any address in it. Everything that is not an address has one
     * key, so it cannot be used to get around the limit.
     */
    public static function fromIp(?string $ip): string
    {
        // The interface of a link-local address, fe80::1%eth0.
        $address = \explode('%', $ip ?? '', 2)[0];
        $packed = false === \filter_var($address, \FILTER_VALIDATE_IP) ? false : \inet_pton($address);
        if (false === $packed) {
            return self::UNKNOWN;
        }

        if (4 === \strlen($packed)) {
            return $address;
        }

        if (\str_starts_with($packed, self::MAPPED_IPV4_PREFIX)) {
            return (string) \inet_ntop(\substr($packed, 12));
        }

        return \inet_ntop(\substr($packed, 0, 8) . \str_repeat("\0", 8)) . '/64';
    }
}
