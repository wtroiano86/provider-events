<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventListing
{
    public function __construct(
        public EventSummary $summary,
        public string $integration,
        public Scope $scope,
        public string $kind,
        public int $version,
        public ?\DateTimeImmutable $occurredAt,
    ) {}
}
