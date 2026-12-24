<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Pierotto\SymfonyCore\Tests\Infrastructure\Mailer\Fixture\MailerKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

$loader = require \dirname(__DIR__, 4) . '/vendor/autoload.php';
\assert($loader instanceof ClassLoader);

$loader->unregister();
\spl_autoload_register(static function (string $class) use ($loader): void {
    if (!\str_starts_with($class, 'Symfony\\Component\\Mailer\\')) {
        $loader->loadClass($class);
    }
});

$timeout = $argv[1] ?? null;
$kernel = new MailerKernel([['smtp_timeout' => $timeout]], null);
// A cached container would skip the build this script is about.
new Filesystem()->remove($kernel->getCacheDir());

try {
    $kernel->boot();
    echo 'booted';
} catch (InvalidConfigurationException $e) {
    echo $e->getMessage();
}
