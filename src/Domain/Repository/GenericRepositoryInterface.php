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
     * Rows that exist, each once. Neither the order nor the keys follow $ids, a repository may
     * promise more in its own interface.
     *
     * @param array<int|string> $ids
     *
     * @return array<T>
     */
    public function findByIds(array $ids): array;

    /**
     * @return list<T>
     */
    public function findAll(): array;
}
