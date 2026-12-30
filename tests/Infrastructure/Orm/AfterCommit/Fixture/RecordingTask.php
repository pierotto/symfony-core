<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests\Infrastructure\Orm\AfterCommit\Fixture;

use Pierotto\SymfonyCore\Domain\Transaction\AfterCommitTaskInterface;

final readonly class RecordingTask implements AfterCommitTaskInterface
{
    /**
     * @param \ArrayObject<int, string> $calls
     */
    public function __construct(
        private string $name,
        private \ArrayObject $calls,
        private ?\Throwable $failure = null,
    ) {
    }

    public function run(): void
    {
        $this->record('run');
    }

    public function discard(): void
    {
        $this->record('discard');
    }

    private function record(string $method): void
    {
        $this->calls->append($method . ' ' . $this->name);

        if (null !== $this->failure) {
            throw $this->failure;
        }
    }
}
