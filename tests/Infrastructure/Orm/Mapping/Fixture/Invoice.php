<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Identity\HasIntIdInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\CreatedAtInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\UpdatedAtInterface;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\CreatedAtTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\IntIdTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\UpdatedAtTrait;

#[ORM\Entity]
class Invoice implements HasIntIdInterface, CreatedAtInterface, UpdatedAtInterface
{
    use CreatedAtTrait;
    use IntIdTrait;
    use UpdatedAtTrait;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    public ?string $note = null;
}
