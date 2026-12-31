<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Pierotto\SymfonyCore\Domain\Cache\InvalidatesPublicCacheInterface;

#[ORM\Entity]
class PublicPage implements InvalidatesPublicCacheInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: Types::INTEGER)]
    public ?int $id = null;

    #[ORM\Column(type: Types::STRING)]
    public string $title = 'First';

    /** @var Collection<int, InternalNote> */
    #[ORM\ManyToMany(targetEntity: InternalNote::class)]
    public Collection $notes;

    public function __construct()
    {
        $this->notes = new ArrayCollection();
    }
}
