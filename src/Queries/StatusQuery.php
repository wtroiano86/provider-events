<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class StatusQuery
{
    public function __construct(public string $integration, public ?Scope $scope = null)
    {
        Internal\Support\Guard::text($integration, 100);
    }
}
