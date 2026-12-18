<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class DismissEvent
{
    public function __construct(
        public string $integration,
        public string $eventId,
        public int $expectedRevision,
        public string $reason,
        public ?Scope $scope = null,
    ) {
        Internal\Support\Guard::text($integration, 100);
        Internal\Support\Guard::id($eventId);
        if ($expectedRevision < 0) {
            throw new \InvalidArgumentException;
        }
        Internal\Support\Guard::code($reason);
    }
}
