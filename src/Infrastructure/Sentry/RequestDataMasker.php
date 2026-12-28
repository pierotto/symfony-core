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
        'credentials', 'code verifier', 'otp', 'totp', 'pin', 'cvc', 'cvv',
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

    /**
     * The length of a text and the number of items, the next pair is used when the previous one is not enough.
     */
    private const array LIMITS = [[1000, 100], [200, 30], [50, 10]];

    private const string EXACT = '=';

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
        $parts = \explode('&', $query);
        foreach ($parts as $index => $part) {
            [$name, $value] = [...\explode('=', $part, 2), ''];
            $masked = $this->mask(\rawurldecode($value), \rawurldecode($name));
            if ($masked !== \rawurldecode($value)) {
                $parts[$index] = $name . '=' . (\is_string($masked) ? $masked : self::HIDDEN);
            }
        }

        return \implode('&', $parts);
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
                $masked[\is_string($key) ? $this->shorten($key, 100) : $key] = $this->maskValue($item, \is_string($key) ? $key : $name, $maxLength, $maxItems, $depth + 1);
            }
            if (\count($value) > $maxItems) {
                $masked['...'] = \sprintf('[%d more items]', \count($value) - $maxItems);
            }

            return $masked;
        }

        if (!\is_scalar($value)) {
            return \sprintf('[%s]', \get_debug_type($value));
        }

        if ($this->contains($name, $this->numbers)) {
            return \preg_replace('/\p{Nd}/u', '#', $this->shorten((string) $value, $maxLength));
        }

        return \is_string($value) ? $this->shorten($value, $maxLength) : $value;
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
