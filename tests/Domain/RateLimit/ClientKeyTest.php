<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\RateLimit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\RateLimit\ClientKey;
use Symfony\Component\HttpFoundation\Request;

final class ClientKeyTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testIdentifiesTheClient(?string $ip, string $expected): void
    {
        self::assertSame($expected, ClientKey::fromIp($ip));
    }

    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function addresses(): iterable
    {
        yield 'IPv4' => ['203.0.113.7', '203.0.113.7'];
        yield 'neighbour in IPv4' => ['203.0.113.8', '203.0.113.8'];
        yield 'IPv6' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'];
        yield 'another address of the same network' => ['2001:db8:1:2:ffff:ffff:ffff:ffff', '2001:db8:1:2::/64'];
        yield 'another network' => ['2001:db8:1:3::1', '2001:db8:1:3::/64'];
        yield 'IPv6 written in full' => ['2001:0DB8:0001:0002:0000:0000:0000:0001', '2001:db8:1:2::/64'];
        yield 'link-local with an interface' => ['fe80::1%eth0', 'fe80::/64'];
        yield 'IPv4 written as IPv6' => ['::ffff:203.0.113.7', '203.0.113.7'];
        yield 'IPv4 written as IPv6 in hexadecimal' => ['::FFFF:cb00:7108', '203.0.113.8'];
        yield 'missing' => [null, 'unknown'];
        yield 'empty' => ['', 'unknown'];
        yield 'not an address' => ['unix:', 'unknown'];
        yield 'with a port' => ['203.0.113.7:443', 'unknown'];
    }

    public function testTakesTheAddressOfARequest(): void
    {
        $request = new Request(server: ['REMOTE_ADDR' => '2001:db8:1:2::1']);

        self::assertSame('2001:db8:1:2::/64', ClientKey::fromIp($request->getClientIp()));
        self::assertSame('unknown', ClientKey::fromIp(new Request()->getClientIp()));
    }
}
