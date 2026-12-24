<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\Utils;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\InvalidRangeException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidScaleException;
use Pierotto\SymfonyCore\Domain\Exception\NotFiniteNumberException;
use Pierotto\SymfonyCore\Domain\Utils\Numbers;

final class NumbersTest extends TestCase
{
    #[DataProvider('provideClamped')]
    public function testClamp(int|float $value, int|float $min, int|float $max, int|float $expected): void
    {
        self::assertSame($expected, Numbers::clamp($value, $min, $max));
    }

    /**
     * @return iterable<string, array{int|float, int|float, int|float, int|float}>
     */
    public static function provideClamped(): iterable
    {
        yield 'inside' => [50, 0, 100, 50];
        yield 'below' => [-1, 0, 100, 0];
        yield 'above' => [101, 0, 100, 100];
        yield 'at the lower bound' => [0, 0, 100, 0];
        yield 'at the upper bound' => [100, 0, 100, 100];
        yield 'negative range' => [0, -20, -10, -10];
        yield 'single value' => [5, 3, 3, 3];
        yield 'limits of int' => [\PHP_INT_MAX, \PHP_INT_MIN, \PHP_INT_MAX, \PHP_INT_MAX];
        yield 'float' => [0.5, 0.0, 1.0, 0.5];
        yield 'float above' => [1.5, 0.0, 1.0, 1.0];
        yield 'float below int bounds' => [-0.5, 0, 100, 0.0];
        yield 'float above int bounds' => [100.5, 0, 100, 100.0];
        yield 'int in float bounds' => [5, 0.5, 9.5, 5.0];
        yield 'int and one float bound' => [5, 0, 9.5, 5.0];
        yield 'infinity' => [\INF, 0, 100, 100.0];
        yield 'negative infinity' => [-\INF, 0, 100, 0.0];
        yield 'open range' => [1.0e300, 0.0, \INF, 1.0e300];
    }

    public function testClampKeepsTheType(): void
    {
        self::assertSame(3, self::addOne(Numbers::clamp(2, 0, 100)));
        self::assertNan(Numbers::clamp(\NAN, 0, 100));
    }

    #[DataProvider('provideInvalidRanges')]
    public function testClampInvalidRange(int|float $min, int|float $max): void
    {
        $this->expectException(InvalidRangeException::class);

        Numbers::clamp(1, $min, $max);
    }

    /**
     * @return iterable<string, array{int|float, int|float}>
     */
    public static function provideInvalidRanges(): iterable
    {
        yield 'reversed' => [100, 0];
        yield 'reversed float' => [0.2, 0.1];
        yield 'NaN as the lower bound' => [\NAN, 1];
        yield 'NaN as the upper bound' => [1, \NAN];
    }

    #[DataProvider('provideRatios')]
    public function testRatioAndPercent(int|float $part, int|float $whole, ?float $ratio, ?float $percent): void
    {
        self::assertSame($ratio, Numbers::ratio($part, $whole));
        self::assertSame($percent, Numbers::percent($part, $whole));
    }

    /**
     * @return iterable<string, array{int|float, int|float, ?float, ?float}>
     */
    public static function provideRatios(): iterable
    {
        yield 'zero divisor' => [1, 0, null, null];
        yield 'zero float divisor' => [1, 0.0, null, null];
        yield 'negative zero divisor' => [1, -0.0, null, null];
        yield 'zero of zero' => [0, 0, null, null];
        yield 'infinity of zero' => [\INF, 0, null, null];
        yield 'zero part' => [0, 5, 0.0, 0.0];
        yield 'whole result is a float' => [6, 3, 2.0, 200.0];
        yield 'without float noise' => [7, 100, 0.07, 7.0];
        yield 'negative divisor' => [1, -4, -0.25, -25.0];
        yield 'negative part' => [-1, 4, -0.25, -25.0];
        yield 'floats' => [0.5, 2.0, 0.25, 25.0];
        yield 'limits of int' => [\PHP_INT_MAX, \PHP_INT_MAX, 1.0, 100.0];
        yield 'infinite part' => [\INF, 2, \INF, \INF];
        yield 'infinite divisor' => [1, \INF, 0.0, 0.0];
    }

    public function testRatioAndPercentOfNan(): void
    {
        self::assertNan(Numbers::ratio(\NAN, 1));
        self::assertNan(Numbers::ratio(1, \NAN));
        self::assertNan(Numbers::percent(\NAN, 1));
        self::assertNull(Numbers::ratio(\NAN, 0));
    }

    #[DataProvider('provideValues')]
    public function testIntOrNullAndFloatOrNull(mixed $value, ?int $int, ?float $float): void
    {
        self::assertSame($int, Numbers::intOrNull($value));
        self::assertSame($float, Numbers::floatOrNull($value));
    }

    /**
     * @return iterable<string, array{mixed, ?int, ?float}>
     */
    public static function provideValues(): iterable
    {
        yield 'int' => [12, 12, 12.0];
        yield 'zero' => [0, 0, 0.0];
        yield 'negative int' => [-12, -12, -12.0];
        yield 'float' => [12.7, null, 12.7];
        yield 'whole float' => [7.0, 7, 7.0];
        yield 'negative whole float' => [-7.0, -7, -7.0];
        yield 'NaN' => [\NAN, null, null];
        yield 'infinity' => [\INF, null, null];
        yield 'negative infinity' => [-\INF, null, null];
        yield 'largest float in int' => [9223372036854774784.0, 9223372036854774784, 9223372036854774784.0];
        yield 'float over int' => [9223372036854775808.0, null, 9223372036854775808.0];
        yield 'smallest int as float' => [-9223372036854775808.0, \PHP_INT_MIN, -9223372036854775808.0];
        yield 'float under int' => [-9223372036854777856.0, null, -9223372036854777856.0];

        yield 'text' => ['12', 12, 12.0];
        yield 'negative text' => ['-12', -12, -12.0];
        yield 'text with plus' => ['+12', 12, 12.0];
        yield 'text with leading zeros' => ['007', 7, 7.0];
        yield 'text with decimals' => ['12.7', null, 12.7];
        yield 'text with zero decimals' => ['7.00', 7, 7.0];
        yield 'text with a tiny fraction' => ['1.00000000000000000001', null, 1.0];
        yield 'text without a whole part' => ['.5', null, 0.5];
        yield 'text with an exponent' => ['1e3', null, 1000.0];
        yield 'text with a negative exponent' => ['5E-1', null, 0.5];
        yield 'text with whitespace around' => [" \t12\n", 12, 12.0];
        yield 'text with a space inside' => ['1 000', null, null];
        yield 'text with a non-breaking space' => ["12\u{A0}", null, null];
        yield 'text with a decimal comma' => ['12,5', null, null];
        yield 'text with a unit' => ['12 px', null, null];
        yield 'hexadecimal text' => ['0x1A', null, null];
        yield 'empty text' => ['', null, null];
        yield 'blank text' => [' ', null, null];
        yield 'word' => ['NAN', null, null];
        yield 'largest int as text' => ['9223372036854775807', \PHP_INT_MAX, 9223372036854775807.0];
        yield 'smallest int as text' => ['-9223372036854775808', \PHP_INT_MIN, -9223372036854775808.0];
        yield 'text over int' => ['9223372036854775808', null, 9223372036854775808.0];
        yield 'text under int' => ['-9223372036854775809', null, -9223372036854775808.0];
        yield 'long text with zero decimals' => ['9007199254740993.0', 9007199254740993, 9007199254740992.0];
        yield 'text over float' => ['1e400', null, null];

        yield 'null' => [null, null, null];
        yield 'true' => [true, null, null];
        yield 'false' => [false, null, null];
        yield 'array' => [[1], null, null];
        yield 'object' => [new \stdClass(), null, null];
    }

    #[DataProvider('provideFixed')]
    public function testFixed(float $number, int $decimals, string $expected): void
    {
        self::assertSame($expected, Numbers::fixed($number, $decimals));
    }

    /**
     * @return iterable<string, array{float, int, string}>
     */
    public static function provideFixed(): iterable
    {
        yield 'padded' => [50.5, 7, '50.5000000'];
        yield 'rounded' => [14.42076789, 7, '14.4207679'];
        yield 'half goes away from zero' => [1.005, 2, '1.01'];
        yield 'negative half goes away from zero' => [-1.005, 2, '-1.01'];
        yield 'no decimals' => [1234.5, 0, '1235'];
        yield 'no thousands separator' => [1234567.891, 2, '1234567.89'];
        yield 'zero' => [0.0, 2, '0.00'];
        yield 'negative zero' => [-0.0, 2, '0.00'];
        yield 'negative rounded to zero' => [-0.001, 2, '0.00'];
        yield 'negative rounded to zero without decimals' => [-0.4, 0, '0'];
        yield 'negative' => [-0.01, 2, '-0.01'];
        yield 'no exponent for a large number' => [1.0e20, 1, '100000000000000000000.0'];
        yield 'no exponent for a small number' => [1.0e-7, 7, '0.0000001'];
    }

    #[DataProvider('provideNotFinite')]
    public function testFixedNotFinite(float $number): void
    {
        $this->expectException(NotFiniteNumberException::class);

        Numbers::fixed($number, 2);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function provideNotFinite(): iterable
    {
        yield 'NaN' => [\NAN];
        yield 'infinity' => [\INF];
        yield 'negative infinity' => [-\INF];
    }

    public function testFixedNegativeScale(): void
    {
        $this->expectException(InvalidScaleException::class);

        Numbers::fixed(1234.5, -2);
    }

    private static function addOne(int $value): int
    {
        return $value + 1;
    }
}
