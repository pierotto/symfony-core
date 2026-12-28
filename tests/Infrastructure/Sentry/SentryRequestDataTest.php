<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Sentry;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Infrastructure\Sentry\RequestDataMasker;
use Pierotto\SymfonyCore\Infrastructure\Sentry\SentryRequestData;
use Sentry\Event;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class SentryRequestDataTest extends TestCase
{
    #[DataProvider('fields')]
    public function testHidesOnlySecrets(string $name, mixed $value, mixed $expected): void
    {
        self::assertSame([$name => $expected], $this->send($this->json([$name => $value]))['data'] ?? null);
    }

    /**
     * @return iterable<string, array{string, mixed, mixed}>
     */
    public static function fields(): iterable
    {
        yield 'password' => ['password', 'Secret1', '[hidden]'];
        yield 'password in a longer name' => ['newPassword', 'Secret1', '[hidden]'];
        yield 'password with an underscore' => ['password_again', 'Secret1', '[hidden]'];
        yield 'password in capitals' => ['PASSWORD', 'Secret1', '[hidden]'];
        yield 'empty password' => ['password', '', ''];
        yield 'missing password' => ['password', null, null];
        yield 'switch' => ['passwordSet', false, false];
        foreach (['pass', 'sdAuthPass', 'passphrase', 'passwd', 'pwd', 'secret', 'clientSecrets', 'loginToken', 'tokens', 'jwt', 'proxyAuthorization', 'credentials', 'code_verifier', 'otp', 'totpCode', 'cvc', 'cvv', 'newpassword', 'X-Apikey', 'apiKeys', 'access_key', 'accesstoken', 'privateKey', 'user[password][first]'] as $name) {
            yield 'secret in ' . $name => [$name, 'abc', '[hidden]'];
        }
        yield 'record of a token' => ['apiTokenId', 12, 12];
        yield 'whole name of the application' => ['code', '123456', '[hidden]'];
        yield 'only a part of that name' => ['countryCode', 'CZ', 'CZ'];
        yield 'personal number' => ['personalNumber', '12', '##'];
        yield 'personal id' => ['personalId', '900101/1234', '######/####'];
        yield 'card number' => ['cardNumber', '4111 1111', '#### ####'];
        yield 'numeric pin' => ['pin', 1234, '[hidden]'];
        yield 'key of an API' => ['apiKey', 'abc', '[hidden]'];
        yield 'nested credential' => ['credential', ['id' => 'abc'], '[hidden]'];
        yield 'field of the application' => ['loginTicket', 'abc', '[hidden]'];
        yield 'part of a word' => ['shipping', 'PPL', 'PPL'];
        yield 'what the SDK would hide' => ['residence', 'Praha', 'Praha'];
        yield 'author' => ['author', 'Karel', 'Karel'];
        yield 'plain key' => ['keyword', 'zmrzlina', 'zmrzlina'];
        yield 'e-mail' => ['email', 'karel@example.com', 'karel@example.com'];
        yield 'phone' => ['phone', '+420 777 123 456', '+420 777 123 456'];
        yield 'birth number' => ['birthNumber', '900101/1234', '######/####'];
        yield 'nonsense in a birth number' => ['birthNumber', 'nevím, mám pas 12', 'nevím, mám pas ##'];
        yield 'birth number as an integer' => ['birth_number', 9001011234, '##########'];
        yield 'digits of the application' => ['accountNumber', '19-123/0100', '##-###/####'];
        yield 'number' => ['amount', 12.5, 12.5];
        yield 'list named by its field' => ['passwords', ['a', 'b'], '[hidden]'];
        yield 'list of birth numbers' => ['birthNumber', ['900101/1234'], ['######/####']];
        yield 'object in a list' => ['people', [['name' => 'Karel', 'token' => 'abc']], [['name' => 'Karel', 'token' => '[hidden]']]];
        yield 'long text' => ['photo', \str_repeat('a', 1001), \str_repeat('a', 1000) . '... [1001 characters]'];
    }

    public function testShortensALongList(): void
    {
        $data = $this->send($this->json(['ids' => \range(1, 103)]))['data'] ?? null;

        self::assertIsArray($data);
        self::assertIsArray($data['ids']);
        self::assertCount(101, $data['ids']);
        self::assertSame('[3 more items]', $data['ids']['...']);
    }

    public function testStopsInADeepStructure(): void
    {
        $content = \str_repeat('{"child":', 30) . '"bottom"' . \str_repeat('}', 30);
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);

        $sent = \json_encode($this->send($request), \JSON_THROW_ON_ERROR);

        self::assertStringContainsString('[1 more items]', $sent);
        self::assertStringNotContainsString('bottom', $sent);
    }

    public function testReadsAFormWithAFile(): void
    {
        $file = new UploadedFile(__FILE__, 'photo.jpg', 'image/jpeg', \UPLOAD_ERR_INI_SIZE, true);
        $request = Request::create('/', 'POST', ['user' => ['name' => 'Karel', 'password' => 'Secret1']], files: ['photos' => [$file]]);

        self::assertSame([
            'user' => ['name' => 'Karel', 'password' => '[hidden]'],
            'photos' => ['[file photo.jpg, image/jpeg, error 1]'],
        ], $this->send($request)['data'] ?? null);
    }

    public function testKeepsTheFieldsNextToAFileOfTheSameForm(): void
    {
        $file = new UploadedFile(__FILE__, 'photo.jpg', 'image/jpeg', \UPLOAD_ERR_OK, true);
        $request = Request::create('/', 'POST', ['product' => ['name' => 'Zmrzlina']], files: ['product' => ['photo' => $file]]);

        self::assertSame(['product' => ['name' => 'Zmrzlina', 'photo' => '[file photo.jpg, image/jpeg, error 0]']], $this->send($request)['data'] ?? null);
    }

    /**
     * Sentry would refuse the event, so the error would never show up.
     */
    #[DataProvider('large')]
    public function testFitsIntoAnEvent(mixed $value, string $expected): void
    {
        $sent = \json_encode($this->send($this->json(['rows' => $value])), \JSON_THROW_ON_ERROR);

        self::assertLessThan(101_000, \strlen($sent));
        self::assertStringContainsString($expected, $sent);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function large(): iterable
    {
        yield 'many long texts' => [\array_fill(0, 100, \array_fill_keys(\range('a', 'j'), \str_repeat('x', 400))), 'xxxx... [400 characters]'];
        yield 'long name of a field' => [[\str_repeat('n', 300_000) => 1], 'nnnn... [300000 characters]'];
        yield 'too much even when shortened' => [\array_fill(0, 10, \array_fill(0, 10, \array_fill(0, 10, \array_fill(0, 10, 'abcdefghij')))), '[too much data, '];
    }

    public function testKeepsAllDigitsOfALargeNumber(): void
    {
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"id":12345678901234567890123}');

        self::assertSame(['id' => '12345678901234567890123'], $this->send($request)['data'] ?? null);
    }

    public function testReadsTheMainRequest(): void
    {
        $requestStack = new RequestStack();
        $requestStack->push($this->json(['name' => 'Karel']));
        $requestStack->push(Request::create('/fragment'));

        $event = (new SentryRequestData($requestStack, new RequestDataMasker()))(Event::createEvent());

        self::assertSame(['data' => ['name' => 'Karel']], $event->getRequest());
    }

    #[DataProvider('unreadable')]
    public function testSaysWhyABodyIsMissing(string $type, string $content, string $expected): void
    {
        self::assertSame($expected, $this->send(Request::create('/', 'POST', server: ['CONTENT_TYPE' => $type], content: $content))['data'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function unreadable(): iterable
    {
        yield 'broken JSON' => ['application/ld+json', '{"password": "Secret1"', '[invalid JSON: Syntax error, 22 bytes]'];
        yield 'another type' => ['text/plain', 'password=Secret1', '[text/plain, 16 bytes]'];
        yield 'too long' => ['application/json', '"' . \str_repeat('a', 500_000) . '"', '[JSON too long to read, 500002 bytes]'];
    }

    public function testKeepsInvalidUtf8FromFailing(): void
    {
        self::assertSame(['name' => 'Kar?l'], $this->send(Request::create('/', 'POST', ['name' => "Kar\xFFl"]))['data'] ?? null);
    }

    public function testMasksTheQueryStringAndKeepsTheRest(): void
    {
        $sent = $this->send(null, [
            'method' => 'GET',
            'url' => 'https://example.com/reset?token=abc&page=2',
            'query_string' => 'api%5Fkey=abc&page=2&filter%5Bname%5D=Jan+Nov%C3%A1k&flag',
            'headers' => ['Referer' => ['https://example.com/reset?token=abc&page=1'], 'X-Api-Key' => ['abc'], 'Accept' => ['*/*']],
        ]);

        self::assertSame([
            'method' => 'GET',
            'url' => 'https://example.com/reset?token=[hidden]&page=2',
            'query_string' => 'api%5Fkey=[hidden]&page=2&filter%5Bname%5D=Jan+Nov%C3%A1k&flag',
            'headers' => ['Referer' => ['https://example.com/reset?token=[hidden]&page=1'], 'X-Api-Key' => '[hidden]', 'Accept' => ['*/*']],
        ], $sent);
    }

    public function testAddsNothingToARequestWithoutABody(): void
    {
        self::assertSame(['method' => 'GET'], $this->send(Request::create('/'), ['method' => 'GET']));
    }

    /**
     * The SDK would throw the whole event away.
     */
    public function testNeverFails(): void
    {
        $request = new class extends Request {
            public function getContent(bool $asResource = false): never
            {
                throw new \LogicException('The body has been read already, token abc.');
            }
        };

        self::assertSame(['data' => '[not readable: LogicException]'], $this->send($request, ['url' => 'https://example.com/?token=abc']));
    }

    /**
     * @param array<mixed> $data
     */
    private function json(array $data): Request
    {
        return Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/ld+json; charset=utf-8'], content: \json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $collected what the SDK has put into the event
     *
     * @return array<string, mixed>
     */
    private function send(?Request $request, array $collected = []): array
    {
        $requestStack = new RequestStack();
        if (null !== $request) {
            $requestStack->push($request);
        }
        $event = Event::createEvent();
        $event->setRequest($collected);

        return (new SentryRequestData($requestStack, new RequestDataMasker(['ticket', '=code'], ['account number'])))($event)->getRequest();
    }
}
