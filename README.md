# Symfony core

Building blocks that layered Symfony applications otherwise copy from one another:

- a clock with date arithmetic that tests can freeze
- a generic Doctrine repository that only reads
- exact decimal numbers and money

## Installation

Requires PHP 8.5 and Symfony 8.1.

```bash
composer require pierotto/symfony-core
```

Without Symfony Flex, add `Pierotto\SymfonyCore\SymfonyCoreBundle` to `config/bundles.php`. It must be the first bundle when you set the [timezone](#timezone).

`Domain` holds what the domain of an application may use, it knows neither Symfony nor Doctrine. `Infrastructure` holds the implementations to extend.

## Timezone

```yaml
# config/packages/symfony_core.yaml
symfony_core:
    timezone: Europe/Prague # or '%env(APP_TIMEZONE)%'
```

The bundle makes it PHP's default timezone when the kernel boots, so the clock, Doctrine and plain PHP all use it. An environment variable is read at that moment, one build of an application can run in several timezones.

With the option set, the bundle must be the first one in `config/bundles.php`. Symfony Flex adds it further down, so move the line:

```php
// config/bundles.php
return [
    Pierotto\SymfonyCore\SymfonyCoreBundle::class => ['all' => true],
    Symfony\Bundle\FrameworkBundle\FrameworkBundle::class => ['all' => true],
    // …
];
```

Bundles boot in this order and `FrameworkBundle` already creates loggers. Monolog would keep the server's timezone in them. In any other order the container build fails with an `InvalidConfigurationException`.

- Without the option PHP keeps the timezone it has and the order of bundles does not matter.
- A value that is not a timezone identifier, an empty one included, stops the boot with an `InvalidConfigurationException`.
- Code that runs before the kernel boots, or without it, still has the timezone from `php.ini`.
- Calls of `date_default_timezone_set()` in `public/index.php` and `bin/console` can be deleted.
- Doctrine stores a `datetime` without its timezone. Another timezone than the one the data was written in shifts the existing values.

## Clock

Inject `Pierotto\SymfonyCore\Domain\Clock\ClockInterface`. It extends the PSR-20 clock and always returns a plain `\DateTimeImmutable`:

```php
$expiresAt = $this->clock->addDays($this->clock->now(), 14);
```

- `now()` is in PHP's default timezone. Calculations keep the timezone of their input.
- Seconds, minutes and hours are elapsed time. Days, months and years move the date and keep the time of day.
- Months overflow as in PHP: 31 January plus one month is 3 March.

Conversions keep the moment and change only the timezone:

```php
$this->clock->toUtc($dateTime);
$this->clock->toDefaultTimezone($dateTime);
$this->clock->toTimezone($dateTime, 'America/New_York');
```

`parseUtc()` reads text that another system stores in UTC and returns it in the default timezone. An offset in the text wins over UTC:

```php
$this->clock->parseUtc('2027-07-01 12:00:00'); // 14:00 in Europe/Prague
```

`parseDate()` reads a date from outside. It accepts only an existing date written as `YYYY-MM-DD` and returns its midnight in the default timezone. Anything else throws an `\InvalidArgumentException`:

```php
$this->clock->parseDate('2027-02-28'); // 2027-02-28 00:00
$this->clock->parseDate('2027-02-30'); // \InvalidArgumentException
```

`createFromFormat()` checks only the format. A date that does not exist moves on as in PHP, 30 February becomes 2 March.

Tests freeze it with Symfony's `ClockSensitiveTrait`:

```php
self::mockTime('2027-03-01 08:00');
```

An application that needs more operations extends both the interface and the class:

```php
interface ClockInterface extends \Pierotto\SymfonyCore\Domain\Clock\ClockInterface
{
    public function nextWorkday(\DateTimeImmutable $dateTime): \DateTimeImmutable;
}

#[AsAlias(ClockInterface::class)]
class AppClock extends \Pierotto\SymfonyCore\Infrastructure\Clock\SystemClock implements ClockInterface
{
    // …
}
```

## Money

`Pierotto\SymfonyCore\Domain\Money\Decimal` is an exact decimal number, `Pierotto\SymfonyCore\Domain\Money\Money` an amount in an ISO 4217 currency. Both are immutable. They are built on `brick/math` and `brick/money`, but none of their types or exceptions gets out.

Nothing is rounded silently. Rounding takes PHP's `\RoundingMode`, and where it is optional, leaving it out throws a `RoundingRequiredException` once a digit would be lost.

```php
$net = Decimal::of('100')->divide('1.21', 4, \RoundingMode::HalfAwayFromZero);
$net->toString(4); // 82.6446
$net->toString(2); // RoundingRequiredException
$net->toString(2, \RoundingMode::HalfAwayFromZero); // 82.64
```

- `of()` and the operands take an `int`, a `Decimal` or a text such as `-12.50`. An exponent, a fraction, a space or a decimal comma throws an `InvalidDecimalException`.
- `fromFloat()` keeps 15 significant digits, so `0.1 + 0.2` is `0.3`. Digits before the decimal point always stay. `NaN` and infinity throw an `InvalidDecimalException`.
- `add()`, `subtract()` and `multiply()` are exact, only `divide()` and `round()` round. Multiply first and divide last to round once.
- `toString()` returns exactly the given number of places. `toInt()` refuses decimals without a rounding mode. `toFloat()` is as precise as a float.
- Values are compared, not their notation: `1.0` equals `1.00`. Use `isEqualTo()`, PHP's `==` may take two long numbers for equal.
- `Decimal::min()` and `Decimal::max()` return one of two, `Decimal::max($value, Decimal::zero())` cuts off negative values.

`Money` always has as many decimal places as its currency, two for CZK, none for JPY and three for KWD:

```php
$price = Money::of('1234.50', 'CZK');
$price->amount; // Decimal
$price->currency; // CZK
$price->toMinor(); // 123450
Money::ofMinor(123450, 'CZK'); // the same amount

Money::of('10.005', 'CZK'); // RoundingRequiredException
Money::of('10.005', 'CZK', \RoundingMode::HalfAwayFromZero); // 10.01

$price->multiply('0.15', \RoundingMode::HalfAwayFromZero); // 15 %
$price->divide(3, \RoundingMode::HalfAwayFromZero);
```

- Calculate a result with several steps on `$price->amount` and create the `Money` at the end. `Money` rounds after every step.
- Adding, subtracting and comparing different currencies throws a `CurrencyMismatchException`, a code outside ISO 4217 an `UnknownCurrencyException`.

`convertTo()` multiplies by a given rate and rounds once, to the places of the target currency or to a multiple of a step:

```php
$eur = Money::of('10.01', 'EUR');
$eur->convertTo('CZK', '25.125', \RoundingMode::HalfAwayFromZero); // 251.50
$eur->convertTo('CZK', '25.125', \RoundingMode::AwayFromZero, step: 1); // 252.00
```

A rate or a step that is not positive, a step finer than the currency and a rate other than 1 to the same currency throw an `InvalidConversionException`.

`format()` needs the PHP extension `intl`, without it or with an unknown locale it throws a `MoneyFormattingException`. Nothing else needs the extension.

```php
$price->format('cs_CZ'); // 1 234,50 Kč
Money::of(1234, 'CZK')->format('cs_CZ', hideZeroDecimals: true); // 1 234 Kč
```

The spaces are the non-breaking ones of the locale. Large amounts keep all their digits, one whose whole part does not fit into an `int` throws a `NumberOutOfRangeException`.

All these exceptions extend `Pierotto\SymfonyCore\Domain\Exception\MoneyException`.

## Repository

```php
/** @extends GenericRepositoryInterface<OrderInterface> */
interface OrderRepositoryInterface extends GenericRepositoryInterface
{
    public function create(): OrderInterface;
}

/** @extends AbstractGenericRepository<OrderInterface> */
#[AsAlias(OrderRepositoryInterface::class)]
class OrderRepository extends AbstractGenericRepository implements OrderRepositoryInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    public function create(): OrderInterface
    {
        return new Order();
    }
}
```

- `findOneOrNull(int|string $id)` returns null for an unknown identifier and for a malformed UUID or ULID.
- `findOne(int|string $id)` throws `EntityNotFoundException` for the same. Its message names neither the class nor the identifier.
- Both let Doctrine's `ConversionException` through when the row exists but a column holds a value its type cannot read.
- `findAll()`

Pass an `int` when the key is an integer. MySQL and SQLite read the text `12abc` as 12, so validate such input before it gets here.

There is no `save()` or `remove()`: persistence belongs to the use case and its entity manager.

### Not found

An `EntityNotFoundException` that reaches the kernel is a 404 logged as `info`, not a 500 logged as `critical`. The bundle sets it in `framework.exceptions`, for subclasses too. What the application sets there wins, each value on its own:

```yaml
# config/packages/framework.yaml
framework:
    exceptions:
        Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException:
            log_level: notice # the status stays 404
```

- An entry for a subclass wins over the bundle, an entry for a parent such as `\RuntimeException` does not.
- Symfony replaces the exception with a `NotFoundHttpException` when it logs it. A `kernel.exception` listener with a priority below 0 finds the original in `getPrevious()`.
- A tool that collects exceptions with its own listener instead of reading the log ignores the level. Exclude the exception in its configuration.

API Platform needs nothing more. It takes the status from the replaced exception, so `api_platform.exception_to_status` no longer matches `EntityNotFoundException`: delete that entry, and set any other status than 404 in `framework.exceptions`.
