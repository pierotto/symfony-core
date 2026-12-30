<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm;

/**
 * What a column is compared with in `LIKE`. The text is searched for as it is, `%`, `_` and the escape
 * character in it have no special meaning.
 *
 * An escape character other than the backslash has to be named in the query: `LIKE :pattern ESCAPE '!'`.
 */
final class LikePattern
{
    public const string DEFAULT_ESCAPE = '\\';

    public static function contains(string $text, string $escape = self::DEFAULT_ESCAPE): string
    {
        return '%' . self::escape($text, $escape) . '%';
    }

    public static function startsWith(string $text, string $escape = self::DEFAULT_ESCAPE): string
    {
        return self::escape($text, $escape) . '%';
    }

    public static function endsWith(string $text, string $escape = self::DEFAULT_ESCAPE): string
    {
        return '%' . self::escape($text, $escape);
    }

    private static function escape(string $text, string $escape): string
    {
        if (1 !== \strlen($escape) || '%' === $escape || '_' === $escape) {
            throw new \InvalidArgumentException(\sprintf('"%s" cannot be the escape character of LIKE.', $escape));
        }

        return \strtr($text, [$escape => $escape . $escape, '%' => $escape . '%', '_' => $escape . '_']);
    }
}
