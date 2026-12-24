<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Money;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\NumberSyntax;
use Brick\Math\RoundingMode as BrickRoundingMode;
use Pierotto\SymfonyCore\Domain\Exception\DivisionByZeroException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidDecimalException;
use Pierotto\SymfonyCore\Domain\Exception\InvalidScaleException;
use Pierotto\SymfonyCore\Domain\Exception\NumberOutOfRangeException;
use Pierotto\SymfonyCore\Domain\Exception\RoundingRequiredException;

final readonly class Decimal
{
    /**
     * Text, not a brick object, so that a serialized value survives an upgrade of brick.
     * Without trailing zeros, so that equal numbers always have the same text.
     */
    private string $value;

    private function __construct(BigDecimal $value)
    {
        $this->value = $value->strippedOfTrailingZeros()->toString();
    }

    /**
     * @throws InvalidDecimalException
     */
    public static function of(self|int|string $value): self
    {
        return $value instanceof self ? $value : new self(self::toBrick($value));
    }

    /**
     * Keeps 15 significant digits, the most a float holds reliably. Digits before the decimal point are never rounded.
     *
     * @throws InvalidDecimalException for NaN and infinity
     */
    public static function fromFloat(float $value): self
    {
        if (!\is_finite($value)) {
            throw new InvalidDecimalException(\is_nan($value) ? 'NaN' : 'infinity');
        }

        $decimal = BigDecimal::fromFloatShortest($value);
        $excessDigits = \max(0, $decimal->getPrecision() - \PHP_FLOAT_DIG);

        return new self($decimal->toScale(\max(0, $decimal->getScale() - $excessDigits), BrickRoundingMode::HalfUp));
    }

    public static function zero(): self
    {
        return self::of(0);
    }

    public static function min(self $first, self $second): self
    {
        return $second->isLessThan($first) ? $second : $first;
    }

    public static function max(self $first, self $second): self
    {
        return $second->isGreaterThan($first) ? $second : $first;
    }

    /**
     * @throws InvalidDecimalException
     */
    public function add(self|int|string $other): self
    {
        return new self(self::toBrick($this)->plus(self::toBrick($other)));
    }

    /**
     * @throws InvalidDecimalException
     */
    public function subtract(self|int|string $other): self
    {
        return new self(self::toBrick($this)->minus(self::toBrick($other)));
    }

    /**
     * @throws InvalidDecimalException
     */
    public function multiply(self|int|string $factor): self
    {
        return new self(self::toBrick($this)->multipliedBy(self::toBrick($factor)));
    }

    /**
     * @throws DivisionByZeroException
     * @throws InvalidDecimalException
     * @throws InvalidScaleException
     */
    public function divide(self|int|string $divisor, int $scale, \RoundingMode $roundingMode): self
    {
        $divisor = self::toBrick($divisor);

        if ($divisor->isZero()) {
            throw new DivisionByZeroException();
        }

        return new self(self::toBrick($this)->dividedBy(
            $divisor,
            self::requireScale($scale),
            self::toBrickRoundingMode($roundingMode),
        ));
    }

    /**
     * @throws InvalidScaleException
     */
    public function round(int $scale, \RoundingMode $roundingMode): self
    {
        return new self($this->toScale($scale, $roundingMode));
    }

    /**
     * @throws InvalidDecimalException
     */
    public function compareTo(self|int|string $other): int
    {
        return self::toBrick($this)->compareTo(self::toBrick($other));
    }

    /**
     * @throws InvalidDecimalException
     */
    public function isEqualTo(self|int|string $other): bool
    {
        return 0 === $this->compareTo($other);
    }

    /**
     * @throws InvalidDecimalException
     */
    public function isGreaterThan(self|int|string $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    /**
     * @throws InvalidDecimalException
     */
    public function isGreaterThanOrEqualTo(self|int|string $other): bool
    {
        return $this->compareTo($other) >= 0;
    }

    /**
     * @throws InvalidDecimalException
     */
    public function isLessThan(self|int|string $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    /**
     * @throws InvalidDecimalException
     */
    public function isLessThanOrEqualTo(self|int|string $other): bool
    {
        return $this->compareTo($other) <= 0;
    }

    public function isZero(): bool
    {
        return 0 === $this->compareTo(0);
    }

    public function isPositive(): bool
    {
        return $this->compareTo(0) > 0;
    }

    public function isNegative(): bool
    {
        return $this->compareTo(0) < 0;
    }

    /**
     * @throws InvalidScaleException
     * @throws RoundingRequiredException when the value has more places and no rounding mode is given
     *
     * @return numeric-string with exactly $scale decimal places
     */
    public function toString(int $scale, ?\RoundingMode $roundingMode = null): string
    {
        return $this->toScale($scale, $roundingMode)->toString();
    }

    /**
     * @throws NumberOutOfRangeException
     */
    public function toFloat(): float
    {
        $float = (float) $this->value;

        if (!\is_finite($float)) {
            throw new NumberOutOfRangeException($this->value, 'float');
        }

        return $float;
    }

    /**
     * @throws NumberOutOfRangeException
     * @throws RoundingRequiredException when the value has decimal places and no rounding mode is given
     */
    public function toInt(?\RoundingMode $roundingMode = null): int
    {
        $integer = $this->toScale(0, $roundingMode);

        try {
            return $integer->toInt();
        } catch (MathException $e) {
            throw new NumberOutOfRangeException($integer->toString(), 'int', $e);
        }
    }

    private function toScale(int $scale, ?\RoundingMode $roundingMode): BigDecimal
    {
        $value = self::toBrick($this);
        $scale = self::requireScale($scale);

        if (null === $roundingMode && $value->getScale() > $scale) {
            throw new RoundingRequiredException($this->value, $scale);
        }

        return $value->toScale(
            $scale,
            null === $roundingMode ? BrickRoundingMode::Unnecessary : self::toBrickRoundingMode($roundingMode),
        );
    }

    private static function toBrick(self|int|string $value): BigDecimal
    {
        if (\is_int($value)) {
            return BigDecimal::of($value);
        }

        $text = $value instanceof self ? $value->value : $value;

        try {
            return BigDecimal::parse($text, NumberSyntax::DECIMAL, \PHP_INT_MAX);
        } catch (MathException $e) {
            throw new InvalidDecimalException($text, $e);
        }
    }

    /**
     * @return non-negative-int
     */
    private static function requireScale(int $scale): int
    {
        return $scale >= 0 ? $scale : throw new InvalidScaleException($scale);
    }

    private static function toBrickRoundingMode(\RoundingMode $roundingMode): BrickRoundingMode
    {
        return match ($roundingMode) {
            \RoundingMode::HalfAwayFromZero => BrickRoundingMode::HalfUp,
            \RoundingMode::HalfTowardsZero => BrickRoundingMode::HalfDown,
            \RoundingMode::HalfEven => BrickRoundingMode::HalfEven,
            \RoundingMode::HalfOdd => BrickRoundingMode::HalfOdd,
            \RoundingMode::TowardsZero => BrickRoundingMode::Down,
            \RoundingMode::AwayFromZero => BrickRoundingMode::Up,
            \RoundingMode::NegativeInfinity => BrickRoundingMode::Floor,
            \RoundingMode::PositiveInfinity => BrickRoundingMode::Ceiling,
        };
    }
}
