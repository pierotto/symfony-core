<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\EventListener\Fixture;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Timestamp\CreatedAtInterface;
use Pierotto\SymfonyCore\Domain\Timestamp\NotAnEdit;
use Pierotto\SymfonyCore\Domain\Timestamp\UpdatedAtInterface;

#[ORM\Entity]
class Post implements CreatedAtInterface, UpdatedAtInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    #[ORM\Column(type: Types::STRING)]
    public string $title = 'Title';

    #[NotAnEdit]
    #[ORM\Column(type: Types::INTEGER)]
    public int $score = 0;

    #[ORM\Embedded]
    public Address $address;

    #[NotAnEdit]
    #[ORM\Embedded]
    public Statistics $statistics;

    /** @var Collection<int, Label> */
    #[ORM\ManyToMany(targetEntity: Label::class)]
    #[ORM\JoinTable(name: 'post_label')]
    public Collection $labels;

    /** @var Collection<int, Label> */
    #[NotAnEdit]
    #[ORM\ManyToMany(targetEntity: Label::class)]
    #[ORM\JoinTable(name: 'post_suggested_label')]
    public Collection $suggestedLabels;

    /** @var Collection<int, Comment> */
    #[ORM\OneToMany(targetEntity: Comment::class, mappedBy: 'post', cascade: ['persist', 'remove'])]
    public Collection $comments;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    public function __construct()
    {
        $this->address = new Address();
        $this->statistics = new Statistics();
        $this->labels = new ArrayCollection();
        $this->suggestedLabels = new ArrayCollection();
        $this->comments = new ArrayCollection();
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(\DateTimeImmutable $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }
}
