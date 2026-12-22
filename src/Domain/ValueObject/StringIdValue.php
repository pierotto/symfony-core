<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\ValueObject;

/**
 * An identifier as it arrives from outside, whatever type the entity stores it as.
 */
readonly class StringIdValue implements \Stringable
{
    final public function __construct(
        private int|string|null $id,
    ) {
    }

    public static function create(int|string|null $id): static
    {
        return new static($id);
    }

    public static function createPlaceholder(): static
    {
        return new static(null);
    }

    public function __toString(): string
    {
        return $this->getStringValue();
    }

    public function getStringValue(): string
    {
        return (string) $this->id;
    }

    /**
     * Zero counts as empty, no database hands it out as an identifier.
     */
    public function isEmpty(): bool
    {
        return \in_array($this->id, [null, '', 0, '0'], true);
    }
}
