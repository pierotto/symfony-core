<?php

declare(strict_types=1);

use Pierotto\SymfonyCore\Domain\Exception\StoredFileNotFoundException;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalImageVariants;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\ProfileFactory;

require \dirname(__DIR__, 4) . '/vendor/autoload.php';

\assert(isset($argv[1], $argv[2], $argv[3]));
/** @var array<string, mixed> $config */
$config = \json_decode($argv[1], true, flags: \JSON_THROW_ON_ERROR);
$variants = new LocalImageVariants(ProfileFactory::create($config));

try {
    for ($count = 0; $count < (int) $argv[3]; ++$count) {
        $variants->make($argv[2], overwrite: true);
        echo '.';
    }
} catch (StoredFileNotFoundException) {
    echo 'deleted';
}
