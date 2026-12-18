<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventDetails
{
    public function __construct(
        public EventListing $event,
        public string $eventKey,
        public ?string $activityKey,
        public ?string $reference,
        public int $cycleAttempts,
        public ?\DateTimeImmutable $leaseExpiresAt,
        public ?\DateTimeImmutable $payloadExpiresAt,
        public bool $technicalRetryEligible,
    ) {}
}
