<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Orm\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\ConversionException;
use Pierotto\SymfonyCore\Domain\Exception\EntityNotFoundException;
use Pierotto\SymfonyCore\Domain\Repository\GenericRepositoryInterface;

/**
 * @template T of object
 *
 * @extends ServiceEntityRepository<T>
 *
 * @implements GenericRepositoryInterface<T>
 */
abstract class AbstractGenericRepository extends ServiceEntityRepository implements GenericRepositoryInterface
{
    public function findOneOrNull(int|string $id): ?object
    {
        try {
            return $this->find($id);
        } catch (ConversionException $exception) {
            // Doctrine throws the same exception for a column of the loaded row.
            if ($this->isConvertibleIdentifier($id)) {
                throw $exception;
            }

            return null;
        }
    }

    /**
     * The message names neither the class nor the identifier: it may end up in an HTTP response.
     */
    public function findOne(int|string $id): object
    {
        return $this->findOneOrNull($id) ?? throw new EntityNotFoundException('Entity not found.');
    }

    public function findByIds(array $ids): array
    {
        // One malformed identifier would fail the query for all the others.
        $ids = \array_values(\array_filter($ids, $this->isConvertibleIdentifier(...)));
        if ([] === $ids) {
            return [];
        }

        return $this->findBy([$this->getClassMetadata()->getSingleIdentifierFieldName() => $ids]);
    }

    private function isConvertibleIdentifier(int|string $id): bool
    {
        $entityManager = $this->getEntityManager();
        [$params, $types] = $entityManager->getUnitOfWork()
            ->getEntityPersister($this->getEntityName())
            ->expandParameters([$this->getClassMetadata()->getSingleIdentifierFieldName() => $id]);

        try {
            foreach ($params as $index => $param) {
                $type = $types[$index];
                if (\is_string($type)) {
                    $entityManager->getConnection()->convertToDatabaseValue($param, $type);
                }
            }
        } catch (ConversionException) {
            return false;
        }

        return true;
    }
}
