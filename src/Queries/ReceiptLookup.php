<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ReceiptLookup
{
    public function __construct(public string $integration, public string $id, public ?Scope $scope = null)
    {
        Internal\Support\Guard::text($integration, 100);
        Internal\Support\Guard::id($id);
    }
}
