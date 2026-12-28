<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Identity;

interface HasIntIdInterface extends HasIdInterface
{
    public function getId(): int;
}
