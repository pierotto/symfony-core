<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Sentry;

use Pierotto\SymfonyCore\Infrastructure\Sentry\SentryRequestData;
use Pierotto\SymfonyCore\Tests\TestKernel;
use Sentry\Event;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class SentryConfigurationTest extends KernelTestCase
{
    public function testHidesTheUsualFieldsAndTheConfiguredOnes(): void
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        \assert($requestStack instanceof RequestStack);
        $requestStack->push(Request::create('/', 'POST', ['password' => 'a', 'login_ticket' => 'b', 'accountNumber' => '12', 'name' => 'Karel']));
        $sentryRequestData = self::getContainer()->get('test.sentry_request_data');
        \assert($sentryRequestData instanceof SentryRequestData);

        self::assertSame(
            ['data' => ['password' => '[hidden]', 'login_ticket' => '[hidden]', 'accountNumber' => '##', 'name' => 'Karel']],
            $sentryRequestData->addTo(Event::createEvent())->getRequest(),
        );
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }
}
