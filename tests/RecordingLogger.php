<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Tests;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger
{
    /**
     * @var list<mixed>
     */
    public array $exceptionLevels = [];

    /**
     * @var list<array{mixed, string, mixed[]}>
     */
    public array $records = [];

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, (string) $message, $context];
        if (isset($context['exception'])) {
            $this->exceptionLevels[] = $level;
        }
    }
}
