<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture;

use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Infrastructure\Orm\Repository\AbstractGenericRepository;

/**
 * @extends AbstractGenericRepository<Category>
 */
final class CategoryRepository extends AbstractGenericRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Category::class);
    }
}
