<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ProviderEvent
{
    /** @param array<string,mixed> $facts */
    public function __construct(
        public string $eventId,
        public string $kind,
        public ?string $activityId = null,
        public ?\DateTimeImmutable $occurredAt = null,
        public array $facts = [],
        public int $version = 1,
    ) {}
}
