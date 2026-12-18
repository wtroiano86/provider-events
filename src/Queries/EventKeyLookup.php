<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventKeyLookup
{
    public function __construct(
        public string $integration,
        public string $eventKey,
        public ?Scope $scope = null,
    ) {
        Internal\Support\Guard::text($integration, 100);
        if (! preg_match('/^[a-f0-9]{64}$/D', $eventKey)) {
            throw new \InvalidArgumentException;
        }
    }
}
