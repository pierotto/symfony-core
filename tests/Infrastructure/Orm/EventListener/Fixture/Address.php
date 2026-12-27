<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Timestamp\NotAnEdit;

#[ORM\Embeddable]
class Address
{
    #[ORM\Column(type: Types::STRING)]
    public string $city = 'Prague';

    #[NotAnEdit]
    #[ORM\Column(type: Types::INTEGER)]
    public int $checks = 0;

    #[NotAnEdit]
    #[ORM\Embedded]
    public Statistics $statistics;

    #[ORM\Embedded]
    public Geocoding $geocoding;

    public function __construct()
    {
        $this->statistics = new Statistics();
        $this->geocoding = new Geocoding();
    }
}
