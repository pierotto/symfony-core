<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

final readonly class UploadSource
{
    public ?string $originalName;

    private function __construct(public ?string $base64, public ?string $path, ?string $originalName)
    {
        // The name comes from a client and Strings refuses invalid UTF-8.
        $this->originalName = null === $originalName ? null : \mb_scrub($originalName, 'UTF-8');
    }

    /**
     * @param string $content base64, alone or in a "data:" URL
     */
    public static function base64(string $content, ?string $originalName = null): self
    {
        return new self($content, null, $originalName);
    }

    /**
     * The file is only read, it must stay in place until it is stored.
     */
    public static function path(string $path, ?string $originalName = null): self
    {
        return new self(null, $path, $originalName);
    }
}
