# Symfony core

Building blocks that layered Symfony applications otherwise copy from one another:

- a clock with date arithmetic that tests can freeze
- a generic Doctrine repository that only reads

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
