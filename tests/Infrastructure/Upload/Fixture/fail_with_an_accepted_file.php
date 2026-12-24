<?php

declare(strict_types=1);

use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalUpload;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;

require \dirname(__DIR__, 4) . '/vendor/autoload.php';

// @phpstan-ignore staticMethod.internalClass (a script has no namespace)
$upload = new LocalUpload(UploadProfile::fromConfig('test', [
    'max_size' => '1M',
    'mime_types' => ['text/plain'],
    'max_pixels' => null,
    'directory' => '/tmp/uploads',
    'path' => '{hash}',
]));

$file = $upload->accept(UploadSource::base64(\base64_encode('content')));
echo $file->path, \is_file($file->path) ? ' exists' : ' missing', \PHP_EOL;
\ini_set('display_errors', '0');
\ini_set('memory_limit', '16M');
echo \strlen(\str_repeat('x', 64 * 1024 ** 2));
