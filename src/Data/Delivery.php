<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Delivery
{
    public function __construct(
        public string $id,
        public string $eventKey,
        public ProviderEvent $event,
        public string $integration,
        public Scope $scope,
        public int $attempt,
        public \DateTimeImmutable $receivedAt,
    ) {}
}
