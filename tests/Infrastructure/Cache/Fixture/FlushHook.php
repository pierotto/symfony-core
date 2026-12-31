<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture;

final class FlushHook
{
    public ?\Closure $onFlush = null;

    public ?\Closure $postFlush = null;

    public function onFlush(): void
    {
        $this->call($this->onFlush);
    }

    public function postFlush(): void
    {
        $this->call($this->postFlush);
    }

    private function call(?\Closure $hook): void
    {
        if (null !== $hook) {
            $hook();
        }
    }
}
