<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture;

use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class BreakablePool extends ArrayAdapter
{
    public bool $isBroken = false;

    public ?\Throwable $failure = null;

    public function delete(string $key): bool
    {
        if (null !== $this->failure) {
            throw $this->failure;
        }

        return !$this->isBroken && parent::delete($key);
    }
}
