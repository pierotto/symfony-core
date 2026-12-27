<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Timestamp\NotAnEdit;

#[ORM\MappedSuperclass]
abstract class CountedRecord
{
    #[NotAnEdit]
    #[ORM\Column(type: Types::INTEGER)]
    private int $visits = 0;

    public function visit(): void
    {
        ++$this->visits;
    }

    public function getVisits(): int
    {
        return $this->visits;
    }
}
