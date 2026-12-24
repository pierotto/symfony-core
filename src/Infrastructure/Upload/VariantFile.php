<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Upload;

use Pierotto\SymfonyCore\Domain\Upload\ImageFormat;

/**
 * @internal
 */
final readonly class VariantFile
{
    public function __construct(
        public VariantProfile $variant,
        public int $scale,
        public ImageFormat $format,
        public string $path,
    ) {
    }
}
