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
        yield 'long name of a field' => [[\str_repeat('n', 300_000) => 1], '[name of 300000 bytes]'];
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
        yield 'broken JSON of the largest size read as it is' => ['application/json', '"' . \str_repeat('a', 499_999), '[invalid JSON: Control character error, possibly incorrectly encoded, 500000 bytes]'];
    }

    public function testReadsTheFieldsNextToALongText(): void
    {
        $photo = \str_repeat('QUJD', 150_000);
        $data = [
            'name' => 'Jan "Honza" \\',
            'photo' => $photo,
            'files' => [['content' => $photo . '"\\'], $photo . '\\"'],
            'password' => 'Secret1' . $photo,
            'loginToken' => [$photo],
            'lat' => 50.1,
        ];

        self::assertSame([
            'name' => 'Jan "Honza" \\',
            'photo' => '[text, 600000 bytes]',
            'files' => [['content' => '[text, 600004 bytes]'], '[text, 600004 bytes]'],
            'password' => '[hidden]',
            'loginToken' => '[hidden]',
            'lat' => 50.1,
        ], $this->send($this->json($data))['data'] ?? null);
    }

    public function testShowsTheStartOfALongTextInABodyThatIsNotTooLong(): void
    {
        self::assertSame(\str_repeat('a', 1000) . '... [499998 characters]', $this->sendJson('"' . \str_repeat('a', 499_998) . '"'));
        self::assertSame('[text, 499999 bytes]', $this->sendJson('"' . \str_repeat('a', 499_999) . '"'));
    }

    #[DataProvider('escapes')]
    public function testReadsEveryEscapeInALongText(string $escape): void
    {
        self::assertSame(['photo' => \sprintf('[text, %d bytes]', 600_000 + \strlen($escape))], $this->sendJson('{"photo":"' . \str_repeat('a', 600_000) . $escape . '"}'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function escapes(): iterable
    {
        foreach (['\"', '\\\\', '\/', '\b', '\f', '\n', '\r', '\t', '\u00e1', '\uD7FF', '\uE000', '\ud83d\ude00', '\uD83D\uDE00'] as $escape) {
            yield $escape => [$escape];
        }
    }

    public function testLimitsWhatIsLeftWithoutTheLongTexts(): void
    {
        $long = '"' . \str_repeat('a', 600_000) . '"';
        $rest = \str_repeat(' ', 500_000 - \strlen('["[text, 600000 bytes]"]'));

        self::assertSame(['[text, 600000 bytes]'], $this->sendJson('[' . $long . $rest . ']'));
        self::assertSame('[JSON too long to read, 1099981 bytes]', $this->sendJson('[' . $long . $rest . ' ]'));
    }

    public function testHidesALongSecretUnderAnEscapedName(): void
    {
        self::assertSame(['password' => '[hidden]'], $this->sendJson('{"p\u0061ssword" : "' . \str_repeat('a', 600_000) . '"}'));
    }

    public function testKeepsWhatTheMaskerShowsWholeNextToALongText(): void
    {
        $longest = \str_repeat('\ud83d\ude00', 1000);

        self::assertSame(
            ['photo' => '[text, 600000 bytes]', 'note' => \str_repeat("\u{1F600}", 1000), 'longer' => '[text, 12001 bytes]'],
            $this->sendJson('{"photo":"' . \str_repeat('a', 600_000) . '","note":"' . $longest . '","longer":"' . $longest . 'a"}'),
        );
    }

    /**
     * Otherwise two long names would become one, and a value under a secret name would be readable.
     */
    public function testJudgesALongNameNextToALongTextAsUsual(): void
    {
        $name = \str_repeat('a ', 7000);

        self::assertSame(
            ['photo' => '[text, 600000 bytes]', '[name of 14008 bytes]' => '[hidden]', '[name of 14000 bytes]' => 'b'],
            $this->sendJson('{"photo":"' . \str_repeat('a', 600_000) . "\",\"{$name}password\" \n: \"Secret1\",\"{$name}\":\"b\"}"),
        );
    }

    #[DataProvider('longAndUnreadable')]
    public function testDescribesALongBodyItCannotRead(string $content, string $expected): void
    {
        self::assertSame(\sprintf($expected, \strlen($content)), $this->sendJson($content));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function longAndUnreadable(): iterable
    {
        $text = 'Secret1' . \str_repeat('a', 600_000);
        $tooLong = '[JSON too long to read, %d bytes]';
        yield 'small texts' => ['[' . \str_repeat('"a",', 200_000) . '"a"]', $tooLong];
        yield 'numbers' => ['[' . \str_repeat('1,', 300_000) . '1]', $tooLong];
        yield 'numbers after a long text' => ['["' . $text . '",' . \str_repeat('1,', 300_000) . '1]', $tooLong];
        yield 'long name' => ['{"' . $text . '":1}', $tooLong];
        yield 'text that is not closed' => ['{"photo":"' . $text, $tooLong];
        yield 'text that ends with a backslash' => ['{"photo":"' . $text . '\\', $tooLong];
        yield 'text closed by an escaped quote only' => ['{"photo":"' . $text . '\"}', $tooLong];
        yield 'unknown escape' => ['{"photo":"' . $text . '\x"}', $tooLong];
        yield 'escape in capitals' => ['{"photo":"' . $text . '\N"}', $tooLong];
        yield 'short unicode escape' => ['{"photo":"' . $text . '\u12"}', $tooLong];
        yield 'half of a surrogate pair' => ['{"photo":"' . $text . '\ud83d"}', $tooLong];
        yield 'other half of a surrogate pair' => ['{"photo":"' . $text . '\ude00"}', $tooLong];
        yield 'new line in a text' => ['{"photo":"' . $text . "\n\"}", $tooLong];
        yield 'zero byte in a text' => ['{"photo":"' . $text . "\0\"}", $tooLong];
        yield 'invalid UTF-8 in a text' => ['{"photo":"' . $text . "\xFF\"}", $tooLong];
        yield 'object that is not closed' => ['{"photo":"' . $text . '"', '[invalid JSON: Syntax error, %d bytes]'];
        yield 'two texts in a row' => ['["' . $text . '""' . $text . '"]', '[invalid JSON: Syntax error, %d bytes]'];
    }

    /**
     * Running out of memory cannot be caught, the event would be lost.
     */
    #[DataProvider('huge')]
    public function testDoesNotCopyAHugeText(string $start, string $repeated, string $end, mixed $expected): void
    {
        $content = \str_pad($start, 40_000_000, $repeated) . $end;
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content);
        \memory_reset_peak_usage();
        $before = \memory_get_usage();

        self::assertSame($expected, $this->send($request)['data'] ?? null);
        self::assertLessThan(1_000_000, \memory_get_peak_usage() - $before);
    }

    /**
     * @return iterable<string, array{string, string, string, mixed}>
     */
    public static function huge(): iterable
    {
        yield 'photo' => ['{"lat":50.1,"photo":"', 'QUJD', '"}', ['lat' => 50.1, 'photo' => '[text, 39999979 bytes]']];
        yield 'escaped text' => ['{"lat":50.1,"text":"', '\"', '"}', ['lat' => 50.1, 'text' => '[text, 39999980 bytes]']];
        yield 'small values' => ['["a"', ',"a"', ']', '[JSON too long to read, 40000001 bytes]'];
        yield 'text that is not closed' => ['["', 'a', '', '[JSON too long to read, 40000000 bytes]'];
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

    #[DataProvider('urls')]
    public function testHidesSecretsInAUrl(string $url, string $expected): void
    {
        self::assertSame(['link' => $expected, 'nested' => [['link' => $expected]]], $this->send($this->json(['link' => $url, 'nested' => [['link' => $url]]]))['data'] ?? null);

        $address = $this->send(null, ['url' => $url, 'headers' => ['Referer' => [$url]]]);
        self::assertSame(['url' => $expected, 'headers' => ['Referer' => [$expected]]], $address);

        $query = (new RequestDataMasker(['=code']))->maskQuery('next=' . \rawurlencode($url));
        self::assertStringNotContainsString('&', $query);
        self::assertSame('next=' . $expected, \rawurldecode($query));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'credentials and a token' => ['https://user:heslo@host/a?token=abc&page=2', 'https://[hidden]@host/a?token=[hidden]&page=2'];
        yield 'no path' => ['https://user:heslo@host?token=abc', 'https://[hidden]@host?token=[hidden]'];
        yield 'only a user, it may be a token' => ['https://ghp_abc@host/a', 'https://[hidden]@host/a'];
        yield 'another scheme' => ['mysql://root:heslo@localhost:3306/app', 'mysql://[hidden]@localhost:3306/app'];
        yield 'compound scheme' => ['jdbc:mysql://root:heslo@localhost/app', 'jdbc:mysql://[hidden]@localhost/app'];
        yield 'no scheme' => ['//user:heslo@host/a', '//[hidden]@host/a'];
        yield 'only a path' => ['/reset?token=abc&page=2', '/reset?token=[hidden]&page=2'];
        yield 'backslashes' => ['https:\\\\user:heslo@host\\a', 'https:\\\\[hidden]@host\\a'];
        yield 'at sign in a password' => ['https://user:he@slo@host/a', 'https://[hidden]@host/a'];
        yield 'slash in a password' => ['https://user:he/slo@host/a', 'https://[hidden]@host/a'];
        yield 'question mark in a password' => ['https://user:he?slo@host/a?page=2', 'https://[hidden]@host/a?page=2'];
        yield 'hash in a password' => ['https://user:he#slo@host/a', 'https://[hidden]@host/a'];
        yield 'space in a password' => ['https://user:he slo@host/a', 'https://[hidden]@host/a'];
        yield 'at sign and a slash in a password' => ['https://user:h@e/s=lo@host/a?page=2', 'https://[hidden]@host/a?page=2'];
        yield 'at sign and a question mark in a password' => ['https://user:h@e?slo@host/a?page=2', 'https://[hidden]@host/a?page=2'];
        foreach (['/heslo', '?heslo', '#heslo', '12#heslo', '12?heslo'] as $password) {
            yield 'password ' . $password => ['https://user:' . $password . '@host/a', 'https://[hidden]@host/a'];
        }
        yield 'scope of a package' => ['https://user:heslo@host/@scope/pkg', 'https://[hidden]@host/@scope/pkg'];
        yield 'URL as a parameter' => ['https://host/?https://user:heslo@inner/?page=2&page=1', 'https://host/?https://[hidden]@inner/?page=2&page=1'];
        yield 'encoded URL as a parameter' => ['https://host/?https%3A%2F%2Fuser%3Aheslo%40inner%2F&page=1', 'https://host/?https://[hidden]@inner/&page=1'];
        yield 'URL as a fragment' => ['https://host/?page=1#https://user:heslo@inner/', 'https://host/?page=1#https://[hidden]@inner/'];
        yield 'encoded URL as a fragment' => ['https://host/?page=1#https%3A%2F%2Fuser%3Aheslo%40inner%2F', 'https://host/?page=1#https://[hidden]@inner/'];
        yield 'encoded route as a fragment' => ['https://host/?page=1#%2Flogin%3Ftoken%3Dabc', 'https://host/?page=1#/login?token=[hidden]'];
        yield 'URL after a space in a form' => ['https://host/?next=+https%3A%2F%2Fuser%3Aheslo%40inner%2F', 'https://host/?next=+https://[hidden]@inner/'];
        yield 'parameter in a password' => ['https://user:h?e=slo@host/a', 'https://[hidden]@host/a'];
        yield 'e-mail next to credentials' => ['https://user:he/slo@host/a?email=karel@example.com', 'https://[hidden]@host/a?email=karel@example.com'];
        yield 'port parse_url() refuses' => ['https://user:heslo@host:99999/a?token=abc', 'https://[hidden]@host:99999/a?token=[hidden]'];
        yield 'host parse_url() refuses' => ['https:///user:heslo@host?token=abc', 'https:///[hidden]@host?token=[hidden]'];
        yield 'token in a fragment' => ['https://host/a?page=2#access_token=abc&state=1', 'https://host/a?page=2#access_token=[hidden]&state=1'];
        yield 'only a fragment' => ['https://host/a#access_token=abc', 'https://host/a#access_token=[hidden]'];
        yield 'hash in a token' => ['https://host/?token=ab#cd', 'https://host/?token=[hidden]'];
        yield 'hash and a slash in a token' => ['https://host/?token=ab#/cd', 'https://host/?token=[hidden]'];
        yield 'route in a fragment' => ['https://host/#/login?code=abc&page=2', 'https://host/#/login?code=[hidden]&page=2'];
        yield 'encoded name' => ['https://host/?api%5Fkey=abc', 'https://host/?api%5Fkey=[hidden]'];
        yield 'number of a person' => ['https://host/?birthNumber=900101/1234', 'https://host/?birthNumber=######/####'];
        yield 'URL in a parameter' => [
            'https://host/?next=https%3A%2F%2Fuser%3Aheslo%40inner%2F%3Ftoken%3Dabc%26page%3D2%23top&page=1',
            'https://host/?next=https://[hidden]@inner/?token=[hidden]%26page=2%23top&page=1',
        ];
        yield 'URL in a parameter, not encoded' => ['https://host/?next=https://user:heslo@inner/?token=abc&page=1', 'https://host/?next=https://[hidden]@inner/?token=[hidden]&page=1'];
        yield 'URL in a parameter, encoded twice' => ['https://host/?next=' . \rawurlencode(\rawurlencode('https://user:heslo@inner/')), 'https://host/?next=https://[hidden]@inner/'];
    }

    #[DataProvider('harmless')]
    public function testKeepsATextWithoutSecrets(string $text): void
    {
        self::assertSame(['text' => $text], $this->send($this->json(['text' => $text]))['data'] ?? null);

        $query = 'text=' . \rawurlencode($text) . '&page=2';
        self::assertSame($query, (new RequestDataMasker())->maskQuery($query));

        self::assertSame($text, (new RequestDataMasker())->maskUrl($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmless(): iterable
    {
        yield 'URL' => ['https://example.com:8080/a%20b/?q=Jan+Nov%C3%A1k&x[]=1&&flag&e=#top'];
        yield 'at sign in a path' => ['https://example.com/@karel'];
        yield 'at sign in a path after a port' => ['http://localhost:5173/@vite/client'];
        yield 'e-mail in a parameter' => ['https://example.com/?email=karel@example.com'];
        yield 'address of IPv6' => ['http://[::1]:8080/@karel'];
        yield 'empty credentials' => ['https://@example.com/'];
        yield 'encoded URL in a parameter' => ['https://example.com/?next=https%3A%2F%2Fexample.org%2F%3Fa%3D1%26b%3D%2525'];
        yield 'encoded URL' => ['https%3A%2F%2Fexample.org%2F%3Fa%3D1'];
        yield 'bytes in another encoding' => ['https://example.com/?q=Nov%E1k&next=https%3A%2F%2Fexample.org%2F%3Fq%3D%25E1'];
        yield 'text after a URL' => ['https://example.com nefunguje, pište na: karel@example.com'];
        yield 'text after a port' => ['https://example.com:8080, pište na karel@example.com'];
        yield 'text after a colon' => ['https://example.com: pište na karel@example.com'];
        yield 'text' => ['Kolik je 50 % z 10? Pište na karel@example.com / 777 123 456 #1'];
        yield 'path' => ['/home/karel@example.com/a: b'];
        yield 'mailto' => ['mailto:karel@example.com?subject=Dotaz'];
    }

    public function testHidesSecretsInAnEncodedUrl(): void
    {
        self::assertSame('https://[hidden]@host?token=[hidden]', (new RequestDataMasker())->maskUrl('https%3A%2F%2Fuser%3Aheslo%40host%3Ftoken%3Dabc'));
        self::assertSame(['link' => 'https://[hidden]@host?token=[hidden]'], $this->send($this->json(['link' => 'https%3A%2F%2Fuser%3Aheslo%40host%3Ftoken%3Dabc']))['data'] ?? null);
    }

    public function testHidesSecretsInAUrlBeforeItShortensIt(): void
    {
        $password = \str_repeat('heslo', 300);
        $path = \str_repeat('a', 985);

        self::assertSame([
            'password' => '[hidden]',
            'long' => 'https://[hidden]@host/',
            'cut' => 'https://h/' . $path . '?toke... [1010 characters]',
            'harmless' => 'https://h/' . \str_repeat('b', 990) . '... [1100 characters]',
        ], $this->send($this->json([
            'password' => 'https://user:heslo@host/',
            'long' => 'https://user:' . $password . '@host/',
            'cut' => 'https://h/' . $path . '?token=abc',
            'harmless' => 'https://h/' . \str_repeat('b', 1090),
        ]))['data'] ?? null);
    }

    public function testHidesCredentialsInAFieldWithANumber(): void
    {
        self::assertSame(['birthNumber' => 'https://[hidden]@host/##'], $this->send($this->json(['birthNumber' => 'https://user:heslo@host/12']))['data'] ?? null);
    }

    public function testHidesSecretsInAUrlWithInvalidUtf8(): void
    {
        $url = "https://us\xFFer:he\xFFslo@host/\xFF?tok%FFen=1&token=a\xFFbc&q=\xFF";
        $expected = 'https://[hidden]@host/??tok%FFen=1&token=[hidden]&q=?';

        self::assertSame(['link' => $expected], $this->send(Request::create('/', 'POST', ['link' => $url]))['data'] ?? null);
        self::assertSame(['url' => $expected], $this->send(null, ['url' => $url]));
    }

    public function testHidesAUrlNestedTooDeep(): void
    {
        $url = 'https://user:heslo@host/?token=abc';
        for ($i = 0; $i < 20; ++$i) {
            $url = 'https://host/?next=' . \rawurlencode($url);
        }

        $sent = $this->send(null, ['url' => $url])['url'] ?? null;

        self::assertIsString($sent);
        self::assertStringStartsWith('https://host/?next=https://host/?next', $sent);
        self::assertStringEndsWith('[hidden]', $sent);
        self::assertStringNotContainsString('heslo', $sent);
        self::assertStringNotContainsString('abc', $sent);
    }

    public function testHidesASecretWithAQuestionMarkInItsName(): void
    {
        self::assertSame(
            'password?=[hidden]&token?x=[hidden]&birthNumber?=######',
            (new RequestDataMasker())->maskQuery('password?=abc&token?x=abc&birthNumber?=900101'),
        );
    }

    /**
     * Running out of memory cannot be caught, the event would be lost.
     */
    public function testDoesNotSplitAHugeUrl(): void
    {
        $url = 'https://user:heslo@host/?' . \str_repeat('a&', 2_000_000);
        \memory_reset_peak_usage();
        $before = \memory_get_usage();

        $sent = $this->send(Request::create('/', 'POST', ['link' => $url]))['data'] ?? null;

        self::assertSame(['link' => 'https://[hidden]@host/?[hidden]'], $sent);
        self::assertLessThan(40_000_000, \memory_get_peak_usage() - $before);
    }

    #[DataProvider('authorizations')]
    public function testHidesAPasswordInTheHeadersSymfonyAdds(string $authorization, string $name, string $expected): void
    {
        $request = Request::create('/', server: ['HTTP_AUTHORIZATION' => $authorization] + ('php-auth-digest' === $name ? [] : ['PHP_AUTH_USER' => 'karel', 'PHP_AUTH_PW' => 'Secret1']));

        $headers = $this->send(null, ['headers' => $request->headers->all()])['headers'] ?? null;

        self::assertIsArray($headers);
        self::assertSame('[hidden]', $headers['authorization']);
        self::assertSame('php-auth-user' === $name ? [$expected] : $expected, $headers[$name]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function authorizations(): iterable
    {
        yield 'password' => ['Basic ' . \base64_encode('karel:Secret1'), 'php-auth-pw', '[hidden]'];
        yield 'user' => ['Basic ' . \base64_encode('karel:Secret1'), 'php-auth-user', 'karel'];
        yield 'digest' => ['Digest username="karel", response="abc"', 'php-auth-digest', '[hidden]'];
    }

    #[DataProvider('jsonForms')]
    public function testDescribesJsonSentAsAForm(string $content): void
    {
        self::assertSame(\sprintf('[JSON sent as a form, %d bytes]', \strlen($content)), $this->send($this->form($content))['data'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function jsonForms(): iterable
    {
        yield 'object' => ['{"currentPassword":"tajne"}'];
        yield 'equals sign' => ['{"note":"a=b","currentPassword":"tajne"}'];
        yield 'ampersand' => ['{"note":"a&b=c","currentPassword":"tajne"}'];
        yield 'list inside' => ['{"users":[{"password":"tajne"}],"note":"a=b"}'];
        yield 'dots and spaces' => ['{ "user.name": "a b", "password": "tajne" }'];
        yield 'list' => ['[{"password":"tajne"}]'];
        yield 'list of texts' => ['["tajne","a=b"]'];
        yield 'list of numbers' => ['[123456, 1]'];
        yield 'list of lists' => ['[[123456],[1]]'];
        yield 'list with an ampersand' => ['[{"note":"a&b=c","password":"tajne"}]'];
        yield 'list with an ampersand, encoded in part' => ['%5B%7B%22note%22:%22a&b=c%22,%22password%22:%22tajne%22%7D%5D'];
        yield 'text' => ['"tajne"'];
        yield 'space at the start' => ['  {"password":"tajne"}'];
        yield 'space before a list' => [' [ {"password":"tajne"}]'];
        yield 'line break at the start' => ["\r\n\t{\"password\":\"tajne\"}"];
        yield 'mark of UTF-8 at the start' => ["\u{FEFF}{\"password\":\"tajne\"}"];
        yield 'encoded' => [\rawurlencode('{"note":"a=b&c","password":"tajne"}')];
        yield 'encoded list' => [\rawurlencode('[{"password":"tajne"}]')];
        yield 'without quotes' => ['{password: tajne}'];
        yield 'broken' => ['{"password":"tajne'];
        yield 'long' => ['{"note":"' . \str_repeat('a', 200) . '","password":"tajne"}'];
    }

    public function testDescribesJsonInANameOfAMultipartForm(): void
    {
        $request = Request::create('/', 'POST', ['{"password":"tajne"}' => ''], server: ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => '120']);

        self::assertSame('[JSON sent as a form, 120 bytes]', $this->send($request)['data'] ?? null);
    }

    public function testKeepsUsualNamesInAForm(): void
    {
        $content = 'user[address][city]=Praha&user[first.name]=Karel&_token=abc&_method=PUT&ids[]=1&ids[]=2&first.name=Jan&note={"a":1}&' . \str_repeat('n', 100) . '=1';

        self::assertSame([
            'user' => ['address' => ['city' => 'Praha'], 'first.name' => 'Karel'],
            '_token' => '[hidden]',
            '_method' => 'PUT',
            'ids' => ['1', '2'],
            'first_name' => 'Jan',
            'note' => '{"a":1}',
            \str_repeat('n', 100) => '1',
        ], $this->send($this->form($content))['data'] ?? null);
    }

    public function testReplacesALongNameInAForm(): void
    {
        $long = \str_repeat('tajne', 21);

        self::assertSame([
            '[name of 105 bytes]' => '1',
            '[name of 105 bytes] 2' => '2',
            'user' => ['[name of 105 bytes]' => '3'],
        ], $this->send($this->form($long . '=1&' . \strtoupper($long) . '=2&user[' . $long . ']=3'))['data'] ?? null);
    }

    /**
     * An application may put a decoded body among the fields of a form.
     */
    public function testKeepsAnyNameInJson(): void
    {
        $data = ['{"a"}' => '1', 'size 5"' => '2', '_x]' => '3'];
        $request = $this->json($data);
        self::assertSame(['data' => $data], $this->send($request));

        $request->request->replace($data);
        self::assertSame(['data' => $data], $this->send($request));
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

    private function sendJson(string $content): mixed
    {
        return $this->send(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $content))['data'] ?? null;
    }

    /**
     * Parsed by PHP, it changes the names.
     */
    private function form(string $content): Request
    {
        \parse_str($content, $fields);

        return Request::create('/', 'POST', $fields, server: ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], content: $content);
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
