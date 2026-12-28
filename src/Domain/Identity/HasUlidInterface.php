<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Identity;

use Symfony\Component\Uid\Ulid;

interface HasUlidInterface extends HasIdInterface
{
    public function getId(): Ulid;
}
