<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\Repository\Fixture;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

#[ORM\Entity(repositoryClass: ArticleRepository::class)]
class Article
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UlidType::NAME)]
        public Ulid $id,
        #[ORM\Column(type: Types::STRING)]
        public string $title,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public ?\DateTimeImmutable $publishedAt = null,
    ) {
    }
}
