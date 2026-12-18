<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Scope
{
    public function __construct(public ?string $tenant = null, public ?string $account = null)
    {
        Internal\Support\Guard::label($tenant);
        Internal\Support\Guard::label($account);
    }
}
