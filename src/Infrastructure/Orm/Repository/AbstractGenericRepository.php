<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\ConversionException;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\Repository\GenericRepositoryInterface;
use Pierotto\SymfonyCore\Domain\ValueObject\StringIdValue;

/**
 * @template T of object
 *
 * @extends ServiceEntityRepository<T>
 *
 * @implements GenericRepositoryInterface<T>
 */
abstract class AbstractGenericRepository extends ServiceEntityRepository implements GenericRepositoryInterface
{
    public function findOneOrNull(StringIdValue $id): ?object
    {
        if ($id->isEmpty()) {
            return null;
        }

        try {
            return $this->find($id->getStringValue());
        } catch (ConversionException) {
            // A malformed identifier matches no row.
            return null;
        }
    }

    /**
     * The message names neither the class nor the identifier: it may end up in an HTTP response.
     */
    public function findOne(StringIdValue $id): object
    {
        return $this->findOneOrNull($id) ?? throw new EntityNotFoundException('Entity not found.');
    }
}
