<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

final readonly class StoredFile
{
    /**
     * @param string $path relative to the directory of the profile, with the extension
     */
    public function __construct(
        public string $path,
        public string $pathWithoutExtension,
        public string $extension,
        public string $mimeType,
        public int $size,
        public ?string $originalName,
    ) {
    }
}
