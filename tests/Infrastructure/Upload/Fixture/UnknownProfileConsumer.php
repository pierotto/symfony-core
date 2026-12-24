<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Upload\Fixture;

use Pierotto\SymfonyCore\Domain\Upload\UploadInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class UnknownProfileConsumer
{
    public function __construct(#[Target('avatr')] public UploadInterface $upload)
    {
    }
}
