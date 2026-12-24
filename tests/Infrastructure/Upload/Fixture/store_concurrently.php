<?php

declare(strict_types=1);

use Pierotto\SymfonyCore\Domain\Exception\FileAlreadyExistsException;
use Pierotto\SymfonyCore\Domain\Upload\UploadSource;
use Pierotto\SymfonyCore\Infrastructure\Upload\LocalUpload;
use Pierotto\SymfonyCore\Infrastructure\Upload\UploadProfile;

require \dirname(__DIR__, 4) . '/vendor/autoload.php';

\assert(isset($argv[1], $argv[2]));
[, $directory, $content] = $argv;
// @phpstan-ignore staticMethod.internalClass (a script has no namespace)
$upload = new LocalUpload(UploadProfile::fromConfig('test', [
    'max_size' => '1M',
    'mime_types' => ['text/plain'],
    'max_pixels' => null,
    'directory' => $directory,
    'path' => 'owner/{recordId}',
]));

// All the processes wait for the same line.
\fgets(\STDIN);
for ($recordId = 0; $recordId < 50; ++$recordId) {
    try {
        $upload->store($upload->accept(UploadSource::base64(\base64_encode($content))), ['recordId' => $recordId]);
        echo $recordId, ' ';
    } catch (FileAlreadyExistsException) {
    }
}
