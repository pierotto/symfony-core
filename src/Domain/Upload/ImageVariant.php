<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

final readonly class ImageVariant
{
    /**
     * @param string $path relative to the directory of the profile, with the extension
     */
    public function __construct(
        public string $name,
        public int $scale,
        public ImageFormat $format,
        public string $path,
        public int $width,
        public int $height,
    ) {
    }
}
