<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Events;

use WTroiano\ProviderEvents\DecisionType;

final readonly class ProviderEventCompleted
{
    public function __construct(
        public string $eventId,
        public string $integration,
        public int $revision,
        public int $attempts,
        public \DateTimeImmutable $at,
        public ?DecisionType $decision,
        public ?string $reason,
    ) {}
}
