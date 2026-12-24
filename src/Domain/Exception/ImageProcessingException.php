<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

/**
 * The fault is on the server, another file would not help.
 */
final class ImageProcessingException extends UploadException
{
}
