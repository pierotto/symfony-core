<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Cache\Fixture;

final class PostFlushRecorder
{
    public int $calls = 0;

    public function postFlush(): void
    {
        ++$this->calls;
    }
}
