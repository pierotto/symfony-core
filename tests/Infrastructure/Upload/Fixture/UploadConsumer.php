<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture;

use Pierotto\SymfonyCore\Domain\Upload\UploadInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class UploadConsumer
{
    public function __construct(
        #[Target('avatar')]
        public UploadInterface $avatarUpload,
        #[Target('product-photo')]
        public UploadInterface $photoUpload,
    ) {
    }
}
