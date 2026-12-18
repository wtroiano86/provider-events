<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Events;

final readonly class ProviderEventConflictDetected
{
    public function __construct(
        public string $eventId,
        public string $integration,
        public int $revision,
        public int $attempts,
        public \DateTimeImmutable $at,
        public string $receiptId,
        public string $reason,
    ) {}
}
