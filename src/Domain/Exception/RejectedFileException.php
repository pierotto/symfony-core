<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

/**
 * The sender can fix it by sending another file, unlike the other upload exceptions.
 */
abstract class RejectedFileException extends UploadException
{
}
