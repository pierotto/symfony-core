<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Utils;

use Pierotto\SymfonyCore\Domain\Exception\InvalidRangeException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidScaleException;
use Pierotto\SymfonyCore\Domain\Exception\NotFiniteNumberException;

final class Numbers
{
    /**
     * @throws InvalidRangeException when a bound is NaN or $min is greater than $max
     *
     * @return ($value is int ? ($min is int ? ($max is int ? int : float) : float) : float)
     */
    public static function clamp(int|float $value, int|float $min, int|float $max): int|float
    {
        if (\is_nan((float) $min) || \is_nan((float) $max) || $min > $max) {
            throw new InvalidRangeException();
        }

        $clamped = match (true) {
            $value < $min => $min,
            $value > $max => $max,
            default => $value,
        };

        return \is_int($value) && \is_int($min) && \is_int($max) ? $clamped : (float) $clamped;
    }

    public static function ratio(int|float $part, int|float $whole): ?float
    {
        return 0.0 === (float) $whole ? null : (float) ($part / $whole);
    }

    public static function percent(int|float $part, int|float $whole): ?float
    {
        // Dividing first would give 7.000000000000001 for 7 of 100
        return self::ratio($part * 100, $whole);
    }

    public static function intOrNull(mixed $value): ?int
    {
        if (\is_string($value)) {
            // A detour through float would silently change a long number
            $number = 1 === \preg_match('/^\s*([+-]?\d+)(?:\.0*)?\s*$/', $value, $matches) && \is_numeric($matches[1])
                ? $matches[1] + 0
                : null;

            return \is_int($number) ? $number : null;
        }

        if (\is_float($value)) {
            // PHP_INT_MAX has no exact float, the nearest one is already out of range
            return \floor($value) === $value && $value >= \PHP_INT_MIN && $value < -(float) \PHP_INT_MIN
                ? (int) $value
                : null;
        }

        return \is_int($value) ? $value : null;
    }

    public static function floatOrNull(mixed $value): ?float
    {
        if (!\is_int($value) && !\is_float($value) && !(\is_string($value) && \is_numeric($value))) {
            return null;
        }

        $float = (float) $value;

        return \is_finite($float) ? $float : null;
    }

    /**
     * @throws InvalidScaleException when $decimals is negative
     * @throws NotFiniteNumberException
     *
     * @return numeric-string
     */
    public static function fixed(float $number, int $decimals): string
    {
        if (!\is_finite($number)) {
            throw new NotFiniteNumberException();
        }

        if ($decimals < 0) {
            throw new InvalidScaleException($decimals);
        }

        return \number_format($number, $decimals, '.', '');
    }
}
