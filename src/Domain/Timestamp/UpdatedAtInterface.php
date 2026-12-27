<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Timestamp;

/**
 * An entity that is given the time of its last edit. An entity without CreatedAtInterface is given
 * it when it is created too.
 */
interface UpdatedAtInterface
{
    /**
     * Null until the first edit when the entity implements CreatedAtInterface too.
     */
    public function getUpdatedAt(): ?\DateTimeImmutable;

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void;
}
