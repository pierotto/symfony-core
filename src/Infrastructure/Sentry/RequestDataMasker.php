<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Sentry;

use Pierotto\SymfonyCore\Domain\Utils\Strings;

/**
 * Hides secrets in the data of a request by the names of the fields and shortens what is long. The rest
 * stays readable, it is there to find out what the user sent.
 */
final readonly class RequestDataMasker
{
    public const string HIDDEN = '[hidden]';

    /**
     * Whole words of a name: `token` covers `loginToken` and `token_hash`, `pin` does not cover `shipping`.
     */
    private const array SECRETS = [
        'pass', 'passphrase', 'pwd', 'secret', 'secrets', 'token', 'tokens', 'jwt', 'authorization', 'credential',
        'credentials', 'code verifier', 'otp', 'totp', 'pin', 'cvc', 'cvv', 'php auth pw', 'php auth digest',
    ];

    /**
     * Anywhere in a name, people write these together: `newpassword`, `X-Apikey`.
     */
    private const array UNMISTAKABLE = ['password', 'passwd', 'apikey', 'accesskey', 'accesstoken', 'privatekey'];

    /**
     * Only the digits are hidden: `######/####` was a number, `do not know` was not.
     */
    private const array NUMBERS = ['birth number', 'personal number', 'personal id', 'card number'];

    /**
     * Sentry refuses an event over 1 MB and the error would never show up.
     */
    private const int MAX_BYTES = 100_000;

    private const int MAX_DEPTH = 10;

    private const int MAX_NAME_LENGTH = 100;

    /**
     * The length of a text and the number of items, the next pair is used when the previous one is not enough.
     */
    private const array LIMITS = [[1000, 100], [200, 30], [50, 10]];

    private const string EXACT = '=';

    /**
     * A URL in a parameter of a URL and so on, the rest is hidden.
     */
    private const int MAX_URL_DEPTH = 5;

    /**
     * Splitting many small parameters takes many times the memory of the text, and running out of it cannot be caught.
     */
    private const int MAX_PARAMETER_BYTES = 50_000;

    /**
     * A form sends a space as a plus sign.
     */
    private const string URL = '~^[\s+]*+(?:[a-z][a-z\d+.-]*+:)*+[/\\\\]~i';

    private const string ENCODED_URL = '~^[\s+]*+[a-z\d+.:-]*+%(?:25)*+(?:3A|2F|5C)~i';

    private const string BEFORE_HOST = '~^[\s+]*+(?:[a-z][a-z\d+.-]*+:)*+[/\\\\]{2,}+~i';

    private const string PARAMETER = '~(&)~';

    /**
     * A fragment has parameters too, or is a URL or a route. Any other hash may belong to a secret before it.
     */
    private const string URL_PARAMETER = '~(&|#(?='
        . '[^&#=]*+='
        . '|[a-z][a-z\d+.-]*+(?::|%(?:25)*+3A)(?:/|%(?:25)*+2F)'
        . '|(?:/|%(?:25)*+2F)[^&#]*?(?:\?|%(?:25)*+3F)'
        . '))~i';

    /** @var list<string> */
    private array $secrets;

    /** @var list<string> */
    private array $numbers;

    /**
     * @param list<string> $secrets fields to hide in addition to the usual ones, `=code` is only the whole name
     * @param list<string> $numbers fields whose digits to hide in addition to the usual ones
     */
    public function __construct(array $secrets = [], array $numbers = [])
    {
        $this->secrets = \array_map($this->term(...), [...self::SECRETS, ...$secrets]);
        $this->numbers = \array_map($this->term(...), [...self::NUMBERS, ...$numbers]);
    }

    public function mask(mixed $value, string $name = ''): mixed
    {
        $size = 0;
        foreach (self::LIMITS as [$maxLength, $maxItems]) {
            $masked = $this->maskValue($value, $name, $maxLength, $maxItems);
            $size = \strlen((string) \json_encode($masked, \JSON_PARTIAL_OUTPUT_ON_ERROR));
            if ($size <= self::MAX_BYTES) {
                return $masked;
            }
        }

        return \sprintf('[too much data, %d bytes even when shortened]', $size);
    }

    /**
     * @param string $query a query string without the question mark
     */
    public function maskQuery(string $query): string
    {
        return \mb_scrub($this->maskParameters($query, self::PARAMETER, self::LIMITS[0][0], 0), 'UTF-8');
    }

    /**
     * @param string $url a relative one too, the whole text is taken for a URL
     */
    public function maskUrl(string $url): string
    {
        $url = 1 === \preg_match(self::ENCODED_URL, $url) ? $this->maskUrlInText($url, 0) : $url;

        // Not before the masking, it puts a question mark in place of a byte and that one ends a host.
        return \mb_scrub($this->maskAddress($url, self::LIMITS[0][0], 0), 'UTF-8');
    }

    private function maskValue(mixed $value, string $name, int $maxLength, int $maxItems, int $depth = 0): mixed
    {
        // An empty value and a switch tell what happened and give nothing away.
        if (null === $value || '' === $value || [] === $value || \is_bool($value)) {
            return $value;
        }

        if ($this->isSecret($name)) {
            return self::HIDDEN;
        }

        if (\is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return \sprintf('[%d more items]', \count($value));
            }

            $masked = [];
            foreach (\array_slice($value, 0, $maxItems, true) as $key => $item) {
                // An item of a list is named by the list.
                $masked[\is_string($key) ? $this->describeLongName($key, $masked) : $key] = $this->maskValue($item, \is_string($key) ? $key : $name, $maxLength, $maxItems, $depth + 1);
            }
            if (\count($value) > $maxItems) {
                $masked['...'] = \sprintf('[%d more items]', \count($value) - $maxItems);
            }

            return $masked;
        }

        if (!\is_scalar($value)) {
            return \sprintf('[%s]', \get_debug_type($value));
        }

        if (\is_string($value)) {
            return $this->maskText($value, $name, $maxLength, 0);
        }

        return $this->contains($name, $this->numbers) ? $this->maskDigits((string) $value) : $value;
    }

    /**
     * A name that long is rather a text sent by mistake, and there is no telling what in it is a secret.
     *
     * @param array<mixed> $used
     */
    private function describeLongName(string $name, array $used): string
    {
        $scrubbed = \mb_scrub($name, 'UTF-8');
        if (Strings::length($scrubbed) <= self::MAX_NAME_LENGTH) {
            return $scrubbed;
        }

        $description = $unique = \sprintf('[name of %d bytes]', \strlen($name));
        for ($number = 2; \array_key_exists($unique, $used); ++$number) {
            $unique = $description . ' ' . $number;
        }

        return $unique;
    }

    private function maskText(string $text, string $name, int $maxLength, int $urlDepth): string
    {
        // In this order, a shortened URL may lack the at sign that ends a password.
        $text = $this->shorten($this->maskUrlInText($text, $urlDepth), $maxLength);

        return $this->contains($name, $this->numbers) ? $this->maskDigits($text) : $text;
    }

    private function maskDigits(string $text): string
    {
        return \preg_replace('/\p{Nd}/u', '#', $text) ?? self::HIDDEN;
    }

    /**
     * A text that is not a URL, or has no secret in it, comes back as it was.
     */
    private function maskUrlInText(string $text, int $depth): string
    {
        if (1 === \preg_match(self::URL, $text)) {
            return $depth < self::MAX_URL_DEPTH ? $this->maskAddress($text, \PHP_INT_MAX, $depth) : self::HIDDEN;
        }

        if (1 !== \preg_match(self::ENCODED_URL, $text)) {
            return $text;
        }

        if ($depth >= self::MAX_URL_DEPTH) {
            return self::HIDDEN;
        }

        $decoded = \rawurldecode($text);
        $masked = $this->maskUrlInText($decoded, $depth + 1);

        return $masked === $decoded ? $text : $masked;
    }

    /**
     * Not parse_url(), it gives up on a URL with a mistake in it and that one holds a password as well.
     */
    private function maskAddress(string $url, int $maxLength, int $depth): string
    {
        $start = 1 === \preg_match(self::BEFORE_HOST, $url, $matches) ? $matches[0] : '';
        $rest = \substr($url, \strlen($start));
        $credentials = '' === $start ? '' : $this->credentials($rest);
        if ('' !== \trim($credentials, ':')) {
            $start .= self::HIDDEN;
            $rest = \substr($rest, \strlen($credentials));
        }

        $pathLength = \strcspn($rest, '?#');
        if ($pathLength === \strlen($rest)) {
            return $start . $rest;
        }

        return $start . \substr($rest, 0, $pathLength + 1)
            . $this->maskParameters(\substr($rest, $pathLength + 1), self::URL_PARAMETER, $maxLength, $depth);
    }

    /**
     * What is before the at sign that ends a user and a password. People forget to encode a password, so it
     * may contain any of the characters that end a host.
     *
     * @param string $rest a URL from the host on
     */
    private function credentials(string $rest): string
    {
        $length = \strcspn($rest, "/\\?# \t\r\n");
        $host = \substr($rest, 0, $length);
        $next = $rest[$length] ?? '';
        // An e-mail in a parameter is not the end of a password.
        $parameters = 1 === \preg_match('~[?#][^?#@=]*+=~', $rest, $matches, \PREG_OFFSET_CAPTURE) ? $matches[0][1] : \strlen($rest);

        if (\str_contains($host, '@')) {
            // Neither is the scope of a package: `/@scope/name`.
            $scope = \strpos($rest, '/@', $length);
            $end = \strrpos(\substr($rest, 0, false === $scope ? $parameters : \min($scope, $parameters)), '@');

            return \substr($rest, 0, (int) $end);
        }

        $end = \strrpos(\substr($rest, 0, $parameters), '@');
        // A sentence may go on after a URL, and `user:12#34@host` only looks like a port.
        $afterPort = \in_array($next, [' ', "\t", "\r", "\n"], true) ? '[:,.;!)]*+' : '';
        $isHost = 1 === \preg_match('~^(?:\[[^\]]*+\]|[^:]*+)(?<port>:\d++)?' . $afterPort . '$~D', $host, $matches);
        if ($isHost && (!isset($matches['port']) || false === $end || !\in_array($next, ['?', '#'], true))) {
            return '';
        }

        if (false === $end) {
            $end = \strrpos($rest, '@');
        }

        return false === $end ? '' : \substr($rest, 0, $end);
    }

    /**
     * @param non-empty-string $separator a pattern with the separator in a group
     */
    private function maskParameters(string $parameters, string $separator, int $maxLength, int $urlDepth): string
    {
        if (\strlen($parameters) > self::MAX_PARAMETER_BYTES) {
            return self::HIDDEN;
        }

        $parts = \preg_split($separator, $parameters, flags: \PREG_SPLIT_DELIM_CAPTURE);
        if (false === $parts) {
            return self::HIDDEN;
        }

        foreach ($parts as $index => $part) {
            // A URL without a name, or a route in a fragment: `#/login?code=abc`.
            $masked = $this->maskUrlInText($part, $urlDepth + 1);
            if ($masked !== $part) {
                $parts[$index] = $part = 1 === \preg_match(self::URL, $part) ? $masked : $this->encodeUrl($masked);
            }

            [$name, $value] = [...\explode('=', $part, 2), ''];
            if ('' === $value) {
                continue;
            }

            $decoded = \rawurldecode($value);
            $decodedName = \rawurldecode($name);
            if ($this->isSecret($decodedName)) {
                $parts[$index] = $name . '=' . self::HIDDEN;

                continue;
            }

            $masked = $this->maskText($decoded, $decodedName, $maxLength, $urlDepth + 1);
            if ($masked !== \mb_scrub($decoded, 'UTF-8')) {
                $parts[$index] = $name . '=' . (1 === \preg_match(self::URL, $masked) ? $this->encodeUrl($masked) : $masked);
            }
        }

        return \implode('', $parts);
    }

    /**
     * Only what would make the parameters of a URL look like those of the outer one.
     */
    private function encodeUrl(string $url): string
    {
        return \str_replace(['%', '&', '#'], ['%25', '%26', '%23'], $url);
    }

    private function shorten(string $text, int $maxLength): string
    {
        // Strings refuses invalid UTF-8 and an error report must not fail on what the client sent.
        $text = \mb_scrub($text, 'UTF-8');
        $length = Strings::length($text);

        return $length > $maxLength ? \sprintf('%s... [%d characters]', Strings::cut($text, $maxLength), $length) : $text;
    }

    private function isSecret(string $name): bool
    {
        $words = $this->words($name);
        // `apiTokenId` points to a record, it is not the token.
        if (\str_ends_with($words, ' id ')) {
            return false;
        }

        $together = \str_replace(' ', '', $words);

        return $this->contains($name, $this->secrets)
            || \array_any(self::UNMISTAKABLE, static fn (string $term): bool => \str_contains($together, $term));
    }

    /**
     * @param list<string> $terms
     */
    private function contains(string $name, array $terms): bool
    {
        $words = $this->words($name);

        return \array_any($terms, static fn (string $term): bool => \str_starts_with($term, self::EXACT)
            ? $words === \substr($term, 1)
            : \str_contains($words, $term));
    }

    private function term(string $field): string
    {
        return (\str_starts_with($field, self::EXACT) ? self::EXACT : '') . $this->words($field);
    }

    /**
     * `newPassword`, `new_password` and `user[new-password]` are the same words, with a space around each.
     */
    private function words(string $name): string
    {
        \preg_match_all('/\p{Lu}+(?!\p{Ll})|\p{Lu}?\p{Ll}+|\d+/u', \mb_scrub($name, 'UTF-8'), $matches);

        return ' ' . Strings::lower(\implode(' ', $matches[0])) . ' ';
    }
}
