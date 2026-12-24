<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

final readonly class AcceptedFile
{
    /**
     * @internal created by {@see UploadInterface::accept()}
     *
     * @param string $path absolute path to the content, valid as long as this object exists
     * @param resource|null $temporaryFile
     */
    public function __construct(
        public string $path,
        public string $mimeType,
        public string $extension,
        public int $size,
        public ?string $originalName,
        // PHP deletes a tmpfile() with its last reference, after a fatal error too.
        // @phpstan-ignore property.onlyWritten
        private mixed $temporaryFile = null,
    ) {
    }
}
