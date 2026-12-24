<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Exception;

/**
 * The variants that are not listed are finished, a repeated call makes only the failed ones.
 */
final class ImageVariantsException extends UploadException
{
    /**
     * @param non-empty-array<string, UploadException> $failures by the path of the variant
     */
    public function __construct(public readonly array $failures)
    {
        $messages = \array_map(
            static fn (string $path, UploadException $failure): string => $path . ': ' . $failure->getMessage(),
            \array_keys($failures),
            $failures,
        );

        parent::__construct('Some variants cannot be made. ' . \implode(' ', $messages), previous: \array_first($failures));
    }
}
