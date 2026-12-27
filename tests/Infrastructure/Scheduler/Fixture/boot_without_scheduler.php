<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Pierotto\SymfonyCore\Tests\Infrastructure\Scheduler\Fixture\SchedulerKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

$loader = require \dirname(__DIR__, 4) . '/vendor/autoload.php';
\assert($loader instanceof ClassLoader);

$loader->unregister();
\spl_autoload_register(static function (string $class) use ($loader): void {
    if (1 !== \preg_match('/^Symfony\\\\Component\\\\(Scheduler|Messenger|Console)\\\\/', $class)) {
        $loader->loadClass($class);
    }
});

$kernel = new SchedulerKernel(['scheduler_max_delay' => $argv[1] ?? null], isSchedulerEnabled: false);
// A cached container would skip the build this script is about.
new Filesystem()->remove($kernel->getCacheDir());

try {
    $kernel->boot();
    echo 'booted';
} catch (InvalidConfigurationException $e) {
    echo $e->getMessage();
}
