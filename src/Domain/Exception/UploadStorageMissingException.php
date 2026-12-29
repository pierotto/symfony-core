<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

/**
 * A mistake in the application, so it is not an UploadException that is handled as a failed upload.
 */
final class UploadStorageMissingException extends \LogicException
{
    public function __construct(string $profile)
    {
        parent::__construct(\sprintf('The upload profile "%1$s" only accepts files. Set "directory" and "path" in "symfony_core.uploads.%1$s" to store them.', $profile));
    }
}
