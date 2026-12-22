<?php

declare(strict_types=1);

use PhpCsFixer\Finder;
use Pierotto\DevStandards\PhpCsFixer\ConfigFactory;

require_once __DIR__ . '/vendor/autoload.php';

return ConfigFactory::create(
    (new Finder())->in([__DIR__ . '/src', __DIR__ . '/tests']),
);
