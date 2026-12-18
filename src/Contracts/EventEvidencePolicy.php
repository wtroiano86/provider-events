<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Contracts;

use WTroiano\ProviderEvents\EventLookup;
use WTroiano\ProviderEvents\ProviderEvent;

interface EventEvidencePolicy
{
    public function authorize(EventLookup $input): void;

    /** @return array<string,mixed> Only fields approved for this request. */
    public function redact(EventLookup $input, ProviderEvent $event): array;
}
