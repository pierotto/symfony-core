<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\Money;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\DivisionByZeroException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidDecimalException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidScaleException;
use Pierotto\SymfonyCore\Domain\Exception\NumberOutOfRangeException;
use Pierotto\SymfonyCore\Domain\Exception\RoundingRequiredException;
use Pierotto\SymfonyCore\Domain\Money\Decimal;

final class DecimalTest extends TestCase
{
    public function testCreatesFromIntTextAndDecimal(): void
    {
        self::assertSame('-12.00', Decimal::of(-12)->toString(2));
        self::assertSame('12.50', Decimal::of('+012.5')->toString(2));
        self::assertSame('12.50', Decimal::of(Decimal::of('12.5'))->toString(2));
        self::assertSame('0', Decimal::zero()->toString(0));
        self::assertSame('100', Decimal::of('100')->toString(0));
    }

    #[DataProvider('provideInvalidTexts')]
    public function testRejectsInvalidText(string $text): void
    {
        $this->expectException(InvalidDecimalException::class);

        Decimal::of($text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidTexts(): iterable
    {
        yield 'empty' => [''];
        yield 'word' => ['abc'];
        yield 'comma' => ['1,5'];
        yield 'space' => ['1 000'];
        yield 'line end' => ["1\n"];
        yield 'exponent' => ['1e1000000000'];
        yield 'fraction' => ['1/4'];
    }

    public function testRejectsAnInvalidOperand(): void
    {
        $this->expectException(InvalidDecimalException::class);

        Decimal::of(1)->add('x');
    }

    #[DataProvider('provideFloats')]
    public function testCreatesFromFloatWithoutBinaryNoise(float $float, string $expected, int $scale): void
    {
        self::assertSame($expected, Decimal::fromFloat($float)->toString($scale));
    }

    /**
     * @return iterable<string, array{float, string, int}>
     */
    public static function provideFloats(): iterable
    {
        yield 'plain' => [0.1, '0.1', 1];
        yield 'sum' => [0.1 + 0.2, '0.3', 1];
        yield 'negative sum' => [-0.1 - 0.2, '-0.3', 1];
        yield 'product' => [1.1 * 1.1, '1.21', 2];
        yield 'difference' => [1.0 - 0.9, '0.1', 1];
        yield 'third' => [1 / 3, '0.333333333333333', 15];
        yield 'fifteen digits' => [1234567890123.45, '1234567890123.45', 2];
        yield 'more than fifteen digits' => [123456789012345.67, '123456789012346', 0];
        yield 'long whole number' => [1234567890123456.0, '1234567890123456', 0];
        yield 'long number with decimals' => [1234567890123456.5, '1234567890123457', 0];
        yield 'exponent' => [1.5e-7, '0.00000015', 8];
        yield 'large' => [1.0e25, '10000000000000000000000000', 0];
        yield 'negative zero' => [-0.0, '0', 0];
    }

    #[DataProvider('provideNonFiniteFloats')]
    public function testRejectsNonFiniteFloat(float $float): void
    {
        $this->expectException(InvalidDecimalException::class);

        Decimal::fromFloat($float);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function provideNonFiniteFloats(): iterable
    {
        yield 'NaN' => [\NAN];
        yield 'infinity' => [\INF];
        yield 'negative infinity' => [-\INF];
    }

    public function testArithmeticIsExact(): void
    {
        self::assertSame('0.3', Decimal::of('0.1')->add('0.2')->toString(1));
        self::assertSame('-0.05', Decimal::of('0.1')->subtract(Decimal::of('0.15'))->toString(2));
        self::assertSame('0.000001', Decimal::of('0.001')->multiply('0.001')->toString(6));
        self::assertSame(
            '100000000000000000000000000.01',
            Decimal::of('99999999999999999999999999.99')->add('0.02')->toString(2),
        );
    }

    public function testOperationsLeaveTheOriginalUnchanged(): void
    {
        $decimal = Decimal::of(5);
        $decimal->add(1);
        $decimal->round(0, \RoundingMode::AwayFromZero);

        self::assertTrue($decimal->isEqualTo(5));
    }

    /**
     * @param array{string, string, string, string, string} $expected
     */
    #[DataProvider('provideRoundingModes')]
    public function testRoundsByEveryMode(\RoundingMode $roundingMode, array $expected): void
    {
        $actual = [];

        foreach (['2.5', '-2.5', '3.5', '2.4', '-2.6'] as $value) {
            $rounded = Decimal::of($value)->round(0, $roundingMode)->toString(0);

            self::assertSame($rounded, Decimal::of($value)->toString(0, $roundingMode));
            self::assertSame($rounded, Decimal::of($value)->divide(1, 0, $roundingMode)->toString(0));
            self::assertSame((int) $rounded, Decimal::of($value)->toInt($roundingMode));
            $actual[] = $rounded;
        }

        self::assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{\RoundingMode, array{string, string, string, string, string}}>
     */
    public static function provideRoundingModes(): iterable
    {
        yield 'half away from zero' => [\RoundingMode::HalfAwayFromZero, ['3', '-3', '4', '2', '-3']];
        yield 'half towards zero' => [\RoundingMode::HalfTowardsZero, ['2', '-2', '3', '2', '-3']];
        yield 'half even' => [\RoundingMode::HalfEven, ['2', '-2', '4', '2', '-3']];
        yield 'half odd' => [\RoundingMode::HalfOdd, ['3', '-3', '3', '2', '-3']];
        yield 'towards zero' => [\RoundingMode::TowardsZero, ['2', '-2', '3', '2', '-2']];
        yield 'away from zero' => [\RoundingMode::AwayFromZero, ['3', '-3', '4', '3', '-3']];
        yield 'negative infinity' => [\RoundingMode::NegativeInfinity, ['2', '-3', '3', '2', '-3']];
        yield 'positive infinity' => [\RoundingMode::PositiveInfinity, ['3', '-2', '4', '3', '-2']];
    }

    public function testEveryRoundingModeIsTested(): void
    {
        self::assertCount(\count(\RoundingMode::cases()), \iterator_to_array(self::provideRoundingModes()));
    }

    public function testDivisionByZero(): void
    {
        $this->expectException(DivisionByZeroException::class);

        Decimal::of(1)->divide('0.00', 2, \RoundingMode::HalfEven);
    }

    /**
     * @param \Closure(Decimal): mixed $operation
     */
    #[DataProvider('provideOperationsWithNegativeScale')]
    public function testRejectsNegativeScale(\Closure $operation): void
    {
        $this->expectException(InvalidScaleException::class);

        $operation(Decimal::of(1));
    }

    /**
     * @return iterable<string, array{\Closure(Decimal): mixed}>
     */
    public static function provideOperationsWithNegativeScale(): iterable
    {
        yield 'divide' => [static fn (Decimal $decimal) => $decimal->divide(1, -1, \RoundingMode::HalfEven)];
        yield 'round' => [static fn (Decimal $decimal) => $decimal->round(-1, \RoundingMode::HalfEven)];
        yield 'toString' => [static fn (Decimal $decimal) => $decimal->toString(-1)];
    }

    public function testComparesByValue(): void
    {
        $decimal = Decimal::of('1.0');

        self::assertTrue($decimal->isEqualTo('1.00'));
        self::assertEquals(Decimal::of('1.00'), $decimal);
        self::assertFalse($decimal->isEqualTo('1.01'));
        self::assertTrue($decimal->isGreaterThan('0.99'));
        self::assertFalse($decimal->isGreaterThan(1));
        self::assertTrue($decimal->isGreaterThanOrEqualTo(1));
        self::assertFalse($decimal->isGreaterThanOrEqualTo('1.01'));
        self::assertTrue($decimal->isLessThan('1.01'));
        self::assertFalse($decimal->isLessThan(1));
        self::assertTrue($decimal->isLessThanOrEqualTo(1));
        self::assertFalse($decimal->isLessThanOrEqualTo('0.99'));
        self::assertSame([1, 0, -1], [$decimal->compareTo(-5), $decimal->compareTo(1), $decimal->compareTo(5)]);
    }

    #[DataProvider('provideSigns')]
    public function testSign(string $value, bool $zero, bool $positive, bool $negative): void
    {
        $decimal = Decimal::of($value);

        self::assertSame(
            [$zero, $positive, $negative],
            [$decimal->isZero(), $decimal->isPositive(), $decimal->isNegative()],
        );
    }

    /**
     * @return iterable<string, array{string, bool, bool, bool}>
     */
    public static function provideSigns(): iterable
    {
        yield 'zero' => ['-0.00', true, false, false];
        yield 'positive' => ['0.01', false, true, false];
        yield 'negative' => ['-0.01', false, false, true];
    }

    public function testMinAndMax(): void
    {
        $smaller = Decimal::of('-3');
        $greater = Decimal::of('2.5');

        self::assertSame($smaller, Decimal::min($smaller, $greater));
        self::assertSame($smaller, Decimal::min($greater, $smaller));
        self::assertSame($greater, Decimal::max($smaller, $greater));
        self::assertSame($greater, Decimal::max($greater, $smaller));
        self::assertTrue(Decimal::max($smaller, Decimal::zero())->isZero());
    }

    public function testConvertsToFloat(): void
    {
        self::assertSame(-12.34, Decimal::of('-12.34')->toFloat());
    }

    public function testRejectsNumberOutOfRangeOfFloat(): void
    {
        $this->expectException(NumberOutOfRangeException::class);

        Decimal::of('1' . \str_repeat('0', 400))->toFloat();
    }

    public function testConvertsToInt(): void
    {
        self::assertSame(-12, Decimal::of('-12.00')->toInt());
        self::assertSame(\PHP_INT_MAX, Decimal::of((string) \PHP_INT_MAX)->toInt());
    }

    public function testRejectsNumberOutOfRangeOfInt(): void
    {
        $this->expectException(NumberOutOfRangeException::class);

        Decimal::of(\PHP_INT_MAX)->add(1)->toInt();
    }

    public function testDoesNotDropDecimalsSilentlyInInt(): void
    {
        $this->expectException(RoundingRequiredException::class);

        Decimal::of('12.01')->toInt();
    }

    public function testDoesNotDropDecimalsSilentlyInText(): void
    {
        $this->expectException(RoundingRequiredException::class);

        Decimal::of('12.001')->toString(2);
    }

    public function testSurvivesSerializationWithoutBrick(): void
    {
        $serialized = \serialize(Decimal::of('1.50'));

        self::assertStringNotContainsString('Brick', $serialized);
        self::assertEquals(Decimal::of('1.5'), \unserialize($serialized));
    }

    public function testRoundsACalculationOnce(): void
    {
        $hours = Decimal::of(50)->divide(60, 10, \RoundingMode::HalfAwayFromZero);

        self::assertSame('0.8333333333', $hours->toString(10));
        self::assertSame(
            '1050',
            $hours->multiply(1200)->multiply('1.05')->round(0, \RoundingMode::AwayFromZero)->toString(0),
        );
        self::assertSame(
            '66.67',
            Decimal::of(100)->multiply(2)->divide(3, 2, \RoundingMode::HalfAwayFromZero)->toString(2),
        );
        self::assertSame(
            '82.6446',
            Decimal::of(100)->divide('1.21', 4, \RoundingMode::HalfAwayFromZero)->toString(4),
        );
    }
}
