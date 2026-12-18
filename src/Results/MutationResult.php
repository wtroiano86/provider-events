<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class MutationResult
{
    public function __construct(public MutationOutcome $outcome) {}
}
