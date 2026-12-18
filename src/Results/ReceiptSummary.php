<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ReceiptSummary
{
    public function __construct(
        public string $id,
        public string $eventId,
        public Disposition $disposition,
        public Channel $channel,
        public ?string $reason,
        public \DateTimeImmutable $receivedAt,
        public int $incomingVersion,
        public int $originalVersion,
        public ?ConflictStatus $conflictStatus,
        public ?\DateTimeImmutable $acknowledgedAt,
        public ?\DateTimeImmutable $resolvedAt,
        public ?string $resolutionReason,
        public Status $eventStatus,
    ) {}
}
