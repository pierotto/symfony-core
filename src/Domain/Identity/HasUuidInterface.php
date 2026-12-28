<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Identity;

use Symfony\Component\Uid\Uuid;

interface HasUuidInterface extends HasIdInterface
{
    public function getId(): Uuid;
}
