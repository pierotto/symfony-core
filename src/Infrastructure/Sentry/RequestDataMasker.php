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
     * Whole words of a name: `password` covers `newPassword` and `password_again`, `pin` does not cover `shipping`.
     */
    private const array SECRETS = [
        'password', 'passwords', 'passwd', 'pwd', 'passphrase', 'secret', 'secrets', 'token', 'jwt', 'authorization',
        'credential', 'credentials', 'api key', 'private key', 'code verifier', 'otp', 'totp', 'pin', 'cvc', 'cvv',
    ];

    /**
     * Only the digits are hidden: `######/####` was a number, `do not know` was not.
     */
    private const array NUMBERS = ['birth number', 'personal number', 'personal id', 'card number'];

    private const int MAX_LENGTH = 1000;
    private const int MAX_ITEMS = 100;
    private const int MAX_DEPTH = 10;

    /** @var list<string> */
    private array $secrets;

    /** @var list<string> */
    private array $numbers;

    /**
     * @param list<string> $secrets fields to hide in addition to the usual ones
     * @param list<string> $numbers fields whose digits to hide in addition to the usual ones
     */
    public function __construct(array $secrets = [], array $numbers = [])
    {
        $this->secrets = \array_map($this->words(...), [...self::SECRETS, ...$secrets]);
        $this->numbers = \array_map($this->words(...), [...self::NUMBERS, ...$numbers]);
    }

    public function mask(mixed $value, string $name = '', int $depth = 0): mixed
    {
        // An empty value and a switch tell what happened and give nothing away.
        if (null === $value || '' === $value || [] === $value || \is_bool($value)) {
            return $value;
        }

        if ($this->contains($name, $this->secrets)) {
            return self::HIDDEN;
        }

        if (\is_array($value)) {
            return $depth < self::MAX_DEPTH ? $this->maskItems($value, $name, $depth) : \sprintf('[%d more items]', \count($value));
        }

        if (!\is_scalar($value)) {
            return \sprintf('[%s]', \get_debug_type($value));
        }

        if ($this->contains($name, $this->numbers)) {
            return \preg_replace('/\p{Nd}/u', '#', $this->shorten((string) $value));
        }

        return \is_string($value) ? $this->shorten($value) : $value;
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

    /**
     * @param array<mixed> $items
     *
     * @return array<mixed>
     */
    private function maskItems(array $items, string $name, int $depth): array
    {
        $masked = [];
        foreach (\array_slice($items, 0, self::MAX_ITEMS, true) as $key => $item) {
            // An item of a list is named by the list.
            $masked[$key] = $this->mask($item, \is_string($key) ? $key : $name, $depth + 1);
        }

        if (\count($items) > self::MAX_ITEMS) {
            $masked['...'] = \sprintf('[%d more items]', \count($items) - self::MAX_ITEMS);
        }

        return $masked;
    }

    private function shorten(string $text): string
    {
        // Strings refuses invalid UTF-8 and an error report must not fail on what the client sent.
        $text = \mb_scrub($text, 'UTF-8');
        $length = Strings::length($text);

        return $length > self::MAX_LENGTH ? \sprintf('%s... [%d characters]', Strings::cut($text, self::MAX_LENGTH), $length) : $text;
    }

    /**
     * @param list<string> $terms
     */
    private function contains(string $name, array $terms): bool
    {
        $words = $this->words($name);

        return \array_any($terms, static fn (string $term): bool => \str_contains($words, $term));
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
