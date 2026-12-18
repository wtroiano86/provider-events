<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class PruningStatus
{
    public function __construct(public int $eligible, public ?int $oldestOverdueSeconds, public int $blocked) {}
}
