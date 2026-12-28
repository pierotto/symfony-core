<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Utils;

use Pierotto\SymfonyCore\Domain\Exception\InvalidUtf8Exception;
use Symfony\Component\String\CodePointString;
use Symfony\Component\String\Exception\InvalidArgumentException;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\String\TruncateMode;

final class Strings
{
    /**
     * NUL and the byte order mark are here because trim() of symfony/string strips them too.
     */
    private const string WHITESPACE = "\0\t\n\x0B\x0C\r \u{85}\u{A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}";

    private const string WHITESPACE_PATTERN = '/[' . self::WHITESPACE . ']++/';

    private const string ELLIPSIS = '…';

    public static function isBlank(?string $text): bool
    {
        return null === self::trimToNull($text);
    }

    public static function trimToNull(?string $text): ?string
    {
        $trimmed = self::wrap($text ?? '')->trim(self::WHITESPACE)->toString();

        return '' === $trimmed ? null : $trimmed;
    }

    public static function length(string $text): int
    {
        return self::wrap($text)->length();
    }

    public static function cut(string $text, int $limit): string
    {
        return self::wrap($text)->slice(0, \max(0, $limit))->toString();
    }

    public static function lower(string $text): string
    {
        return self::wrap($text)->lower()->toString();
    }

    public static function upper(string $text): string
    {
        return self::wrap($text)->upper()->toString();
    }

    public static function trimLower(string $text): string
    {
        return self::wrap($text)->trim(self::WHITESPACE)->lower()->toString();
    }

    public static function collapseWhitespace(string $text): string
    {
        return self::wrap($text)->replaceMatches(self::WHITESPACE_PATTERN, ' ')->trim(' ')->toString();
    }

    public static function removeWhitespace(string $text): string
    {
        return self::wrap($text)->replaceMatches(self::WHITESPACE_PATTERN, '')->toString();
    }

    public static function truncate(string $text, int $limit): string
    {
        $limit = \max(0, $limit);
        $original = self::wrap($text);

        if ($original->length() <= $limit) {
            return $text;
        }

        $trimmed = $original->trim(self::WHITESPACE);
        $truncated = $trimmed->truncate($limit, self::ELLIPSIS, TruncateMode::WordBefore);

        // WordBefore exceeds the limit by the ellipsis when the first word alone does not fit
        if ($truncated->length() > $limit) {
            $truncated = $trimmed->truncate($limit, self::ELLIPSIS, TruncateMode::Char);
        }

        return $truncated->toString();
    }

    public static function ascii(string $text): string
    {
        // Without these rules symfony/string continues with ext-intl or iconv and the result depends on the server
        return self::wrap($text)->ascii([
            'latin-ascii',
            'nfkd',
            '[:nonspacing mark:] remove',
            static fn (string $rest): string => (string) \preg_replace('/[^\x00-\x7F]/u', '?', $rest),
        ])->toString();
    }

    public static function slug(string $text, ?string $locale = null): string
    {
        if (null !== $locale && '' !== $locale) {
            return new AsciiSlugger()->slug(self::wrap($text)->toString(), '-', $locale)->lower()->toString();
        }

        return self::wrap(self::ascii($text))
            ->lower()
            ->replaceMatches('/[^a-z0-9]++/', '-')
            ->trim('-')
            ->toString();
    }

    private static function wrap(string $text): CodePointString
    {
        try {
            return new CodePointString($text);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidUtf8Exception($exception);
        }
    }
}
