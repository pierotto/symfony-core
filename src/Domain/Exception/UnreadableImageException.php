<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

final class UnreadableImageException extends RejectedFileException
{
    /**
     * @param string|null $reason message of the decoder, null when the dimensions in the header cannot be read
     */
    public function __construct(public readonly ?string $reason = null)
    {
        parent::__construct(null === $reason ? 'The dimensions of the image cannot be read.' : 'The image cannot be decoded.');
    }
}
