<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Domain\Batch;

final readonly class BatchResult
{
    /**
     * @param \Throwable|null $stoppedBy what ended the batch early, its record is in neither number
     */
    public function __construct(
        public int $done,
        public int $failed,
        public ?\Throwable $stoppedBy = null,
    ) {
    }
}
