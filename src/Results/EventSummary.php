<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventSummary
{
    public function __construct(
        public string $id,
        public Status $status,
        public ?DecisionType $decision,
        public ?string $reason,
        public int $revision,
        public int $attempts,
        public \DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $availableAt,
        public ?\DateTimeImmutable $completedAt,
        public ?\DateTimeImmutable $dismissedAt,
        public ?string $dismissalReason,
    ) {}
}
