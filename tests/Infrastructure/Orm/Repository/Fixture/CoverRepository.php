<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture;

use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Infrastructure\Orm\Repository\AbstractGenericRepository;

/**
 * @extends AbstractGenericRepository<Cover>
 */
final class CoverRepository extends AbstractGenericRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Cover::class);
    }
}
