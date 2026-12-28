<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture;

use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Identity\HasUuidInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\CreatedAtInterface;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\RequiredCreatedAtTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\UuidIdTrait;

#[ORM\Entity]
class Ticket implements HasUuidInterface, CreatedAtInterface
{
    use RequiredCreatedAtTrait;
    use UuidIdTrait;
}
