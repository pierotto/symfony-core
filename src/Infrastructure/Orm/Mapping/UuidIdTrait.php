<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Mapping;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * For HasUuidInterface, `persist()` makes the identifier.
 * The version is `framework.uid.default_uuid_version`, a time-ordered v7 by default.
 */
trait UuidIdTrait
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: 'doctrine.uuid_generator')]
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $id;

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function hasId(): bool
    {
        return isset($this->id);
    }

    public function getObjectId(): ?string
    {
        return isset($this->id) ? $this->id->toString() : null;
    }
}
