<?php

declare(strict_types=1);

use Pierotto\SymfonyCore\Domain\Exception\MoneyException;
use Pierotto\SymfonyCore\Domain\Money\Money;

// Composer's autoloader checks extensions of the development packages, which are missing here.
\spl_autoload_register(static function (string $class): void {
    $root = \dirname(__DIR__, 4);
    $directories = [
        'Pierotto\\SymfonyCore\\' => $root . '/src/',
        'Brick\\Math\\' => $root . '/vendor/brick/math/src/',
        'Brick\\Money\\' => $root . '/vendor/brick/money/src/',
    ];

    foreach ($directories as $prefix => $directory) {
        if (\str_starts_with($class, $prefix)) {
            require $directory . \str_replace('\\', '/', \substr($class, \strlen($prefix))) . '.php';
        }
    }
});

$money = Money::of('12.50', 'CZK');
echo $money->amount->toString(2), \PHP_EOL;

try {
    echo $money->format('cs_CZ');
} catch (MoneyException $e) {
    echo $e::class;
}
