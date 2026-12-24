<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture\UploadKernel;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Filesystem\Filesystem;

$loader = require \dirname(__DIR__, 4) . '/vendor/autoload.php';
\assert($loader instanceof ClassLoader && isset($argv[1]));
[, $namespace] = $argv;

$loader->unregister();
\spl_autoload_register(static function (string $class) use ($loader, $namespace): void {
    if (!\str_starts_with($class, $namespace)) {
        $loader->loadClass($class);
    }
});

$profile = ['max_size' => '5M', 'mime_types' => ['image/png'], 'directory' => '/tmp/uploads', 'path' => '{hash}'];
$kernel = new UploadKernel(match ($argv[2] ?? null) {
    'configured' => ['uploads' => ['avatar' => $profile]],
    'image' => ['uploads' => ['avatar' => [...$profile, 'max_pixels' => 1000, 'image' => []]]],
    default => [],
});
// A cached container would skip the build this script is about.
new Filesystem()->remove($kernel->getCacheDir());

try {
    $kernel->boot();
    echo 'booted';
} catch (InvalidConfigurationException $e) {
    echo $e->getMessage();
}
