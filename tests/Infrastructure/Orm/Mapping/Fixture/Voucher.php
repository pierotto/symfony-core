<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Mapping\Fixture;

use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Identity\HasUlidInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\CreatedAtInterface;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\CreatedAtTrait;
use Pierotto\SymfonyCore\Infrastructure\Orm\Mapping\UlidIdTrait;

#[ORM\Entity]
class Voucher implements HasUlidInterface, CreatedAtInterface
{
    use CreatedAtTrait;
    use UlidIdTrait;
}
