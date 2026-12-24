<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Upload;

final readonly class StoredImage
{
    /**
     * @param string $path relative to the directory of the profile, with the extension
     * @param int $width width as displayed, after the orientation of the photo
     * @param int $height height as displayed, after the orientation of the photo
     * @param list<ImageVariant> $variants the existing ones, in the order of the configuration
     */
    public function __construct(
        public string $path,
        public int $width,
        public int $height,
        public array $variants,
    ) {
    }
}
