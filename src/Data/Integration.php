<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Integration
{
    /**
     * @param  class-string<Contracts\Adapter>  $adapter
     * @param  class-string<Contracts\Handler>  $handler
     * @param  non-empty-list<positive-int>  $supportedVersions
     */
    public function __construct(
        public string $key,
        public string $adapter,
        public string $handler,
        public Mode $callback = Mode::Queued,
        public Mode $browserReturn = Mode::NavigationOnly,
        public bool $enabled = true,
        public array $supportedVersions = [1],
    ) {}
}
