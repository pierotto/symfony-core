<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

$loader = require \dirname(__DIR__, 4) . '/vendor/autoload.php';
\assert($loader instanceof ClassLoader);

$loader->unregister();
\spl_autoload_register(static function (string $class) use ($loader): void {
    if (!\str_starts_with($class, 'Symfony\\Component\\Mime\\')) {
        $loader->loadClass($class);
    }
});

$profile = ['max_size' => '5M', 'mime_types' => ['image/png'], 'directory' => '/tmp/uploads', 'path' => '{hash}'];
$kernel = new UploadKernel('configured' === ($argv[1] ?? null) ? ['uploads' => ['avatar' => $profile]] : []);
// A cached container would skip the build this script is about.
new Filesystem()->remove($kernel->getCacheDir());

try {
    $kernel->boot();
    echo 'booted';
} catch (InvalidConfigurationException $e) {
    echo $e->getMessage();
}
