<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Repository\Fixture;

use Doctrine\Persistence\ManagerRegistry;
use Pierotto\SymfonyCore\Repository\AbstractGenericRepository;

/**
 * @extends AbstractGenericRepository<Article>
 */
final class ArticleRepository extends AbstractGenericRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Article::class);
    }
}
