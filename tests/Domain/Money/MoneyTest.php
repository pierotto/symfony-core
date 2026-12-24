<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Domain\Money;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pierotto\SymfonyCore\Domain\Exception\CurrencyMismatchException;
use Pierotto\SymfonyCore\Domain\Exception\DivisionByZeroException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidConversionException;
use Pierotto\SymfonyCore\Domain\Exception\MoneyFormattingException;
use Pierotto\SymfonyCore\Domain\Exception\NumberOutOfRangeException;
use Pierotto\SymfonyCore\Domain\Exception\RoundingRequiredException;
use Pierotto\SymfonyCore\Domain\Exception\UnknownCurrencyException;
use Pierotto\SymfonyCore\Domain\Money\Decimal;
use Pierotto\SymfonyCore\Domain\Money\Money;

final class MoneyTest extends TestCase
{
    #[DataProvider('provideMinorAmounts')]
    public function testConvertsMinorUnits(string $amount, string $currency, int $minorAmount): void
    {
        $money = Money::of($amount, $currency);

        self::assertSame($minorAmount, $money->toMinor());
        self::assertSame($currency, $money->currency);
        self::assertEquals($money, Money::ofMinor($minorAmount, $currency));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function provideMinorAmounts(): iterable
    {
        yield 'two decimals' => ['1234.5', 'CZK', 123450];
        yield 'negative' => ['-0.05', 'EUR', -5];
        yield 'no decimals' => ['1500', 'JPY', 1500];
        yield 'three decimals' => ['1.234', 'KWD', 1234];
        yield 'zero' => ['0', 'CZK', 0];
    }

    public function testZero(): void
    {
        self::assertTrue(Money::zero('CZK')->amount->isZero());
        self::assertSame('CZK', Money::zero('CZK')->currency);
    }

    #[DataProvider('provideTooPreciseAmounts')]
    public function testTooPreciseAmountRequiresRounding(string $amount, string $currency, string $rounded): void
    {
        $money = Money::of($amount, $currency, \RoundingMode::HalfAwayFromZero);
        self::assertTrue($money->amount->isEqualTo($rounded));

        $this->expectException(RoundingRequiredException::class);

        Money::of($amount, $currency);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTooPreciseAmounts(): iterable
    {
        yield 'two decimals' => ['10.005', 'CZK', '10.01'];
        yield 'negative' => ['-10.005', 'CZK', '-10.01'];
        yield 'no decimals' => ['10.5', 'JPY', '11'];
        yield 'three decimals' => ['1.2345', 'KWD', '1.235'];
    }

    #[DataProvider('provideUnknownCurrencies')]
    public function testRejectsUnknownCurrency(string $currency): void
    {
        $this->expectException(UnknownCurrencyException::class);

        Money::of(1, $currency);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnknownCurrencies(): iterable
    {
        yield 'unknown' => ['XYZ'];
        yield 'lowercase' => ['czk'];
        yield 'empty' => [''];
    }

    public function testMinorAmountOutOfRange(): void
    {
        $this->expectException(NumberOutOfRangeException::class);

        Money::of(\PHP_INT_MAX, 'CZK')->toMinor();
    }

    public function testArithmetic(): void
    {
        $money = Money::of('10.10', 'CZK');

        self::assertEquals(Money::of('10.05', 'CZK'), $money->add(Money::of('-0.05', 'CZK')));
        self::assertEquals(Money::of('-0.90', 'CZK'), $money->subtract(Money::of(11, 'CZK')));
        self::assertEquals(Money::of('30.30', 'CZK'), $money->multiply(3));
        self::assertEquals(Money::of('1.52', 'CZK'), $money->multiply('0.15', \RoundingMode::HalfAwayFromZero));
        self::assertEquals(Money::of('3.37', 'CZK'), $money->divide(3, \RoundingMode::HalfAwayFromZero));
        self::assertEquals(Money::of(4, 'JPY'), Money::of(10, 'JPY')->divide(3, \RoundingMode::AwayFromZero));
        self::assertEquals(Money::of('10.10', 'CZK'), $money);
    }

    public function testMultiplicationDoesNotRoundSilently(): void
    {
        $this->expectException(RoundingRequiredException::class);

        Money::of('10.10', 'CZK')->multiply('0.15');
    }

    public function testDivisionByZero(): void
    {
        $this->expectException(DivisionByZeroException::class);

        Money::of(1, 'CZK')->divide(0, \RoundingMode::HalfEven);
    }

    public function testComparison(): void
    {
        $money = Money::of(10, 'CZK');
        $same = Money::of('10.00', 'CZK');
        $greater = Money::of('10.01', 'CZK');

        self::assertTrue($money->isEqualTo($same));
        self::assertFalse($money->isEqualTo($greater));
        self::assertTrue($greater->isGreaterThan($money));
        self::assertFalse($same->isGreaterThan($money));
        self::assertTrue($same->isGreaterThanOrEqualTo($money));
        self::assertFalse($money->isGreaterThanOrEqualTo($greater));
        self::assertTrue($money->isLessThan($greater));
        self::assertFalse($money->isLessThan($same));
        self::assertTrue($money->isLessThanOrEqualTo($same));
        self::assertFalse($greater->isLessThanOrEqualTo($money));
        self::assertSame(-1, $money->compareTo($greater));
    }

    /**
     * @param \Closure(Money, Money): mixed $operation
     */
    #[DataProvider('provideOperationsWithAnotherMoney')]
    public function testRejectsDifferentCurrencies(\Closure $operation): void
    {
        $this->expectException(CurrencyMismatchException::class);

        $operation(Money::of(1, 'CZK'), Money::of(1, 'EUR'));
    }

    /**
     * @return iterable<string, array{\Closure(Money, Money): mixed}>
     */
    public static function provideOperationsWithAnotherMoney(): iterable
    {
        yield 'add' => [static fn (Money $a, Money $b) => $a->add($b)];
        yield 'subtract' => [static fn (Money $a, Money $b) => $a->subtract($b)];
        yield 'compareTo' => [static fn (Money $a, Money $b) => $a->compareTo($b)];
        yield 'isEqualTo' => [static fn (Money $a, Money $b) => $a->isEqualTo($b)];
        yield 'isLessThan' => [static fn (Money $a, Money $b) => $a->isLessThan($b)];
    }

    #[DataProvider('provideConversions')]
    public function testConvertsByRate(
        string $amount,
        string $currency,
        string $rate,
        \RoundingMode $roundingMode,
        ?string $step,
        string $expected,
    ): void {
        $converted = Money::of($amount, 'EUR')->convertTo($currency, $rate, $roundingMode, $step);

        self::assertEquals(Money::of($expected, $currency), $converted);
    }

    /**
     * @return iterable<string, array{string, string, string, \RoundingMode, ?string, string}>
     */
    public static function provideConversions(): iterable
    {
        yield 'currency places' => ['10.01', 'CZK', '25.125', \RoundingMode::HalfAwayFromZero, null, '251.50'];
        yield 'no decimals' => ['10.01', 'JPY', '160.55', \RoundingMode::HalfAwayFromZero, null, '1607'];
        yield 'whole units up' => ['10.01', 'CZK', '25.125', \RoundingMode::AwayFromZero, '1', '252'];
        yield 'whole units already' => ['10', 'CZK', '25', \RoundingMode::AwayFromZero, '1', '250'];
        // Rounding to places first would give 251.00 and hide the remainder.
        yield 'rounded once' => ['1', 'CZK', '251.001', \RoundingMode::AwayFromZero, '1', '252'];
        yield 'negative away from zero' => ['-10.01', 'CZK', '25.125', \RoundingMode::AwayFromZero, '1', '-252'];
        yield 'negative towards zero' => ['-10.01', 'CZK', '25.125', \RoundingMode::TowardsZero, '1', '-251'];
        yield 'fractional step' => ['1', 'CHF', '0.93', \RoundingMode::HalfAwayFromZero, '0.05', '0.95'];
        yield 'large step' => ['10', 'HUF', '395.2', \RoundingMode::HalfAwayFromZero, '5', '3950'];
        yield 'same currency' => ['10.40', 'EUR', '1', \RoundingMode::HalfAwayFromZero, '1', '10'];
    }

    #[DataProvider('provideInvalidConversions')]
    public function testRejectsInvalidConversion(string $currency, string $rate, ?string $step): void
    {
        $this->expectException(InvalidConversionException::class);

        Money::of(1, 'EUR')->convertTo($currency, $rate, \RoundingMode::HalfEven, $step);
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function provideInvalidConversions(): iterable
    {
        yield 'zero rate' => ['CZK', '0', null];
        yield 'negative rate' => ['CZK', '-25', null];
        yield 'same currency' => ['EUR', '1.1', null];
        yield 'zero step' => ['CZK', '25', '0'];
        yield 'negative step' => ['CZK', '25', '-1'];
        yield 'step finer than the currency' => ['JPY', '160', '0.5'];
    }

    #[DataProvider('provideFormats')]
    public function testFormatsByLocale(
        string $amount,
        string $currency,
        string $locale,
        bool $hideZeroDecimals,
        string $expected,
    ): void {
        $formatted = Money::of($amount, $currency)->format($locale, $hideZeroDecimals);

        self::assertSame($expected, \preg_replace('/[\x{00A0}\x{202F}]/u', ' ', $formatted));
    }

    /**
     * @return iterable<string, array{string, string, string, bool, string}>
     */
    public static function provideFormats(): iterable
    {
        yield 'Czech' => ['1234.5', 'CZK', 'cs_CZ', false, '1 234,50 Kč'];
        yield 'English' => ['1234.5', 'USD', 'en_US', false, '$1,234.50'];
        yield 'negative' => ['-0.5', 'CZK', 'cs_CZ', false, '-0,50 Kč'];
        yield 'zero' => ['0', 'CZK', 'cs_CZ', false, '0,00 Kč'];
        yield 'whole kept' => ['1234', 'CZK', 'cs_CZ', false, '1 234,00 Kč'];
        yield 'whole hidden' => ['1234', 'CZK', 'cs_CZ', true, '1 234 Kč'];
        yield 'not whole' => ['1234.5', 'CZK', 'cs_CZ', true, '1 234,50 Kč'];
        yield 'no decimals' => ['1234', 'JPY', 'en_US', false, '¥1,234'];
        yield 'three decimals' => ['1.234', 'KWD', 'en_US', false, 'KWD 1.234'];
        yield 'places differ in ICU' => ['1234.56', 'LAK', 'en_US', false, 'LAK 1,234.56'];
        yield 'fifteen digits' => ['1234567890123.45', 'USD', 'en_US', false, '$1,234,567,890,123.45'];
        yield 'large' => ['9007199254740993.07', 'USD', 'en_US', false, '$9,007,199,254,740,993.07'];
        yield 'large negative' => ['-9007199254740993.99', 'CZK', 'cs_CZ', false, '-9 007 199 254 740 993,99 Kč'];
        yield 'large with zeros' => ['1000000000000000.01', 'USD', 'en_US', false, '$1,000,000,000,000,000.01'];
        yield 'large whole hidden' => ['9007199254740993', 'USD', 'en_US', true, '$9,007,199,254,740,993'];
        yield 'large in Indian groups' => ['9007199254740993.07', 'INR', 'en_IN', false, '₹9,00,71,99,25,47,40,993.07'];
        yield 'large in Bengali digits' => ['9007199254740993.07', 'BDT', 'bn_BD', false, '৯,০০,৭১,৯৯,২৫,৪৭,৪০,৯৯৩.০৭৳'];
    }

    public function testFormattingRejectsAmountOutOfRange(): void
    {
        $this->expectException(NumberOutOfRangeException::class);

        Money::of('99999999999999999999', 'CZK')->format('cs_CZ');
    }

    #[DataProvider('provideUnknownLocales')]
    public function testFormattingRejectsUnknownLocale(string $locale): void
    {
        $this->expectException(MoneyFormattingException::class);

        Money::of(1, 'CZK')->format($locale);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideUnknownLocales(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown' => ['xx_YY'];
    }

    public function testOnlyFormattingNeedsIntl(): void
    {
        // Without php.ini, and so without the extensions it loads.
        \exec(
            \escapeshellarg(\PHP_BINARY) . ' -n ' . \escapeshellarg(__DIR__ . '/Fixture/format_without_intl.php') . ' 2>&1',
            $output,
        );

        self::assertSame(['12.50', MoneyFormattingException::class], $output);
    }

    public function testCalculatesPrices(): void
    {
        $rate = Decimal::of(1250);
        self::assertEquals(
            Money::of(2188, 'CZK'),
            Money::of($rate->multiply('1.75')->round(0, \RoundingMode::AwayFromZero), 'CZK'),
        );

        $price = Money::of(100, 'CZK');
        self::assertEquals(
            Money::of('66.67', 'CZK'),
            $price->multiply(2)->divide(3, \RoundingMode::HalfAwayFromZero),
        );

        $total = Money::zero('CZK');

        foreach ([$price, Money::of('0.01', 'CZK'), Money::of('-50', 'CZK')] as $item) {
            $total = $total->add($item);
        }

        self::assertSame('50.01', $total->amount->toString(2));
    }
}
