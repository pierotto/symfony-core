<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Identity;

interface HasIdInterface
{
    /**
     * Ask hasId() first when the entity may not be saved yet.
     */
    public function getId(): int|\Stringable;

    /**
     * False until the entity is persisted, with an identifier made by the database until it is flushed.
     * False again after a removed entity with such an identifier is flushed.
     */
    public function hasId(): bool;

    /**
     * The identifier as a text, for a log, a message or a key of an array. Null when there is none yet.
     */
    public function getObjectId(): ?string;
}
