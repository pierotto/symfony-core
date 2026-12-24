<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class TooManyPixelsException extends RejectedFileException
{
    public function __construct(public readonly int $width, public readonly int $height, public readonly int $maxPixels)
    {
        parent::__construct('The image has too many pixels.');
    }
}
