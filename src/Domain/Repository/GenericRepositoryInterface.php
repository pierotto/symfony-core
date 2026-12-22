<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Repository;

use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;

/**
 * @template T of object
 */
interface GenericRepositoryInterface
{
    /**
     * @return T|null
     */
    public function findOneOrNull(int|string $id): ?object;

    /**
     * @throws EntityNotFoundException
     *
     * @return T
     */
    public function findOne(int|string $id): object;

    /**
     * @return list<T>
     */
    public function findAll(): array;
}
