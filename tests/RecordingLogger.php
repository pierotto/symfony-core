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

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        if (isset($context['exception'])) {
            $this->exceptionLevels[] = $level;
        }
    }
}
