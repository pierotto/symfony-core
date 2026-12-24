<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Money;

use Brick\Money\Currency;
use Brick\Money\Exception\UnknownCurrencyException as BrickUnknownCurrencyException;
use Pierotto\SymfonyCore\Domain\Exception\CurrencyMismatchException;
use Pierotto\SymfonyCore\Domain\Exception\DivisionByZeroException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidConversionException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidDecimalException;
use Pierotto\SymfonyCore\Domain\Exception\MoneyFormattingException;
use Pierotto\SymfonyCore\Domain\Exception\NumberOutOfRangeException;
use Pierotto\SymfonyCore\Domain\Exception\RoundingRequiredException;
use Pierotto\SymfonyCore\Domain\Exception\UnknownCurrencyException;

final readonly class Money
{
    private function __construct(
        public Decimal $amount,
        public string $currency,
    ) {
    }

    /**
     * @throws InvalidDecimalException
     * @throws RoundingRequiredException when the amount has more places than the currency and no rounding mode is given
     * @throws UnknownCurrencyException
     */
    public static function of(Decimal|int|string $amount, string $currency, ?\RoundingMode $roundingMode = null): self
    {
        return new self(
            Decimal::of(Decimal::of($amount)->toString(self::decimalPlaces($currency), $roundingMode)),
            $currency,
        );
    }

    /**
     * @throws UnknownCurrencyException
     */
    public static function ofMinor(int $minorAmount, string $currency): self
    {
        $decimalPlaces = self::decimalPlaces($currency);

        return new self(
            Decimal::of($minorAmount)->divide(10 ** $decimalPlaces, $decimalPlaces, \RoundingMode::HalfEven),
            $currency,
        );
    }

    /**
     * @throws UnknownCurrencyException
     */
    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    /**
     * @throws NumberOutOfRangeException
     */
    public function toMinor(): int
    {
        return $this->amount->multiply(10 ** self::decimalPlaces($this->currency))->toInt();
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function add(self $other): self
    {
        return new self($this->amount->add($this->amountOf($other)), $this->currency);
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function subtract(self $other): self
    {
        return new self($this->amount->subtract($this->amountOf($other)), $this->currency);
    }

    /**
     * @throws InvalidDecimalException
     * @throws RoundingRequiredException when the result has more places than the currency and no rounding mode is given
     */
    public function multiply(Decimal|int|string $factor, ?\RoundingMode $roundingMode = null): self
    {
        return self::of($this->amount->multiply($factor), $this->currency, $roundingMode);
    }

    /**
     * @throws DivisionByZeroException
     * @throws InvalidDecimalException
     */
    public function divide(Decimal|int|string $divisor, \RoundingMode $roundingMode): self
    {
        return new self(
            $this->amount->divide($divisor, self::decimalPlaces($this->currency), $roundingMode),
            $this->currency,
        );
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function compareTo(self $other): int
    {
        return $this->amount->compareTo($this->amountOf($other));
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function isEqualTo(self $other): bool
    {
        return 0 === $this->compareTo($other);
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function isGreaterThan(self $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function isGreaterThanOrEqualTo(self $other): bool
    {
        return $this->compareTo($other) >= 0;
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function isLessThan(self $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    /**
     * @throws CurrencyMismatchException
     */
    public function isLessThanOrEqualTo(self $other): bool
    {
        return $this->compareTo($other) <= 0;
    }

    /**
     * @param Decimal|int|string $rate units of the target currency for one unit of this one
     * @param Decimal|int|string|null $step round to its multiple, 1 means whole units of the target currency
     *
     * @throws InvalidConversionException
     * @throws InvalidDecimalException
     * @throws UnknownCurrencyException
     */
    public function convertTo(
        string $currency,
        Decimal|int|string $rate,
        \RoundingMode $roundingMode,
        Decimal|int|string|null $step = null,
    ): self {
        $rate = Decimal::of($rate);

        if (!$rate->isPositive()) {
            throw new InvalidConversionException('The exchange rate must be positive.');
        }

        if ($currency === $this->currency && !$rate->isEqualTo(1)) {
            throw new InvalidConversionException('The exchange rate of a currency to itself must be 1.');
        }

        $converted = $this->amount->multiply($rate);

        if (null === $step) {
            return self::of($converted, $currency, $roundingMode);
        }

        $step = Decimal::of($step);

        if (!$step->isPositive()) {
            throw new InvalidConversionException('The rounding step must be positive.');
        }

        try {
            self::of($step, $currency);
        } catch (RoundingRequiredException $e) {
            throw new InvalidConversionException(
                \sprintf('The rounding step has more decimal places than %s.', $currency),
                previous: $e,
            );
        }

        return self::of($converted->divide($step, 0, $roundingMode)->multiply($step), $currency);
    }

    /**
     * @throws MoneyFormattingException without the intl extension or for an unknown locale
     * @throws NumberOutOfRangeException when the whole part does not fit into an int
     */
    public function format(string $locale, bool $hideZeroDecimals = false): string
    {
        if (!\extension_loaded('intl')) {
            throw new MoneyFormattingException('Formatting money requires the PHP extension intl.');
        }

        // An empty locale would silently mean the default one of the server.
        if ('' === $locale) {
            throw new MoneyFormattingException('Formatting money requires a locale.');
        }

        try {
            $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
        } catch (\ValueError|\IntlException $e) {
            throw new MoneyFormattingException(\sprintf('Unknown locale "%s".', $locale), previous: $e);
        }

        $whole = $this->amount->round(0, \RoundingMode::TowardsZero);
        $decimalPlaces = $hideZeroDecimals && $whole->isEqualTo($this->amount)
            ? 0
            : self::decimalPlaces($this->currency);
        $digits = $this->amount->toString($decimalPlaces);

        // ICU has its own number of decimal places for some currencies, it would round to it.
        $formatter->setTextAttribute(\NumberFormatter::CURRENCY_CODE, $this->currency);
        $formatter->setAttribute(\NumberFormatter::FRACTION_DIGITS, $decimalPlaces);

        if (\strlen(\ltrim($digits, '-0.')) <= \PHP_FLOAT_DIG) {
            return (string) $formatter->format($this->amount->toFloat());
        }

        // A float would lose digits here. An int is formatted exactly, its zero decimals are then replaced.
        $formatted = (string) $formatter->format($whole->toInt(), \NumberFormatter::TYPE_INT64);

        if (0 === $decimalPlaces) {
            return $formatted;
        }

        $zero = $formatter->getSymbol(\NumberFormatter::ZERO_DIGIT_SYMBOL);
        $localDigits = [];

        for ($digit = 0; $digit <= 9; ++$digit) {
            $localDigits[$digit] = (string) \IntlChar::chr((int) \IntlChar::ord($zero) + $digit);
        }

        $zeros = \str_repeat($zero, $decimalPlaces);

        return \substr_replace(
            $formatted,
            \strtr(\substr($digits, -$decimalPlaces), $localDigits),
            (int) \strrpos($formatted, $zeros),
            \strlen($zeros),
        );
    }

    private function amountOf(self $other): Decimal
    {
        if ($other->currency !== $this->currency) {
            throw new CurrencyMismatchException($this->currency, $other->currency);
        }

        return $other->amount;
    }

    /**
     * @return non-negative-int
     */
    private static function decimalPlaces(string $currency): int
    {
        try {
            return Currency::of($currency)->getDefaultFractionDigits();
        } catch (BrickUnknownCurrencyException $e) {
            throw new UnknownCurrencyException($currency, $e);
        }
    }
}
