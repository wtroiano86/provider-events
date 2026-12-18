<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Result
{
    public function __construct(
        public Context $context,
        public Outcome $outcome,
        public ?string $receiptId = null,
        public ?string $eventId = null,
        public ?string $reason = null,
        public ?string $reference = null,
        public ?Status $status = null,
        public ?DecisionType $decision = null,
        public ?NavigationContext $navigation = null,
    ) {}
}
