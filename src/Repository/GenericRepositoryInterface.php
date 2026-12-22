<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Repository;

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
