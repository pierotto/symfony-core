<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Repository;

use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\ValueObject\StringIdValue;

/**
 * @template T of object
 */
interface GenericRepositoryInterface
{
    /**
     * @return T|null
     */
    public function findOneOrNull(StringIdValue $id): ?object;

    /**
     * @throws EntityNotFoundException
     *
     * @return T
     */
    public function findOne(StringIdValue $id): object;

    /**
     * @return list<T>
     */
    public function findAll(): array;
}
