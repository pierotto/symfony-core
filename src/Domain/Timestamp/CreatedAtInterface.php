<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Timestamp;

/**
 * An entity that is given the time when it was created.
 */
interface CreatedAtInterface
{
    public function getCreatedAt(): ?\DateTimeImmutable;

    public function setCreatedAt(\DateTimeImmutable $createdAt): void;
}
