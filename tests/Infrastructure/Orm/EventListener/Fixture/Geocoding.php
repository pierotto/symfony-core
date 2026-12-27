<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Timestamp\NotAnEdit;

#[ORM\Embeddable]
class Geocoding
{
    #[NotAnEdit]
    #[ORM\Column(type: Types::INTEGER)]
    public int $attempts = 0;
}
