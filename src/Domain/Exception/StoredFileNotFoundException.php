<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class StoredFileNotFoundException extends UploadException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct(\sprintf('The original "%s" does not exist or was replaced.', $path));
    }
}
