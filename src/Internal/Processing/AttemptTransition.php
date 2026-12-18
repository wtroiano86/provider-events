<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Processing;

use WTroiano\ProviderEvents\Events\ProviderEventCompleted;
use WTroiano\ProviderEvents\Events\ProviderEventHeld;
use WTroiano\ProviderEvents\Events\ProviderEventRetryScheduled;

final readonly class AttemptTransition
{
    /** @param array<string, int|string|null> $values */
    public function __construct(
        public array $values,
        public ProviderEventCompleted|ProviderEventHeld|ProviderEventRetryScheduled $notification,
    ) {}
}
