<?php

declare(strict_types=1);

namespace Pierotto\SymfonyCore\Infrastructure\Cache;

use Symfony\Component\HttpKernel\Event\RequestEvent;

final readonly class PublicPageGenerationListener
{
    public function __construct(private PublicPageCache $publicPageCache)
    {
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->publicPageCache->reset();
        $this->publicPageCache->holdGeneration();
    }
}
