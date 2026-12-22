<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Types;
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
    public function findOneOrNull(int|StringIdValue $id): ?object
    {
        $id = \is_int($id) ? StringIdValue::create($id) : $id;

        if ($id->isEmpty() || ($this->hasIntegerIdentifier() && !$this->isInteger($id->getStringValue()))) {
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
    public function findOne(int|StringIdValue $id): object
    {
        return $this->findOneOrNull($id) ?? throw new EntityNotFoundException('Entity not found.');
    }

    private function hasIntegerIdentifier(): bool
    {
        $metadata = $this->getClassMetadata();

        return \in_array(
            $metadata->getTypeOfField($metadata->getSingleIdentifierFieldName()),
            [Types::SMALLINT, Types::INTEGER, Types::BIGINT],
            true,
        );
    }

    /**
     * Databases read "12abc" as 12, so without this check it would find somebody else's row.
     */
    private function isInteger(string $id): bool
    {
        return (string) (int) $id === $id;
    }
}
