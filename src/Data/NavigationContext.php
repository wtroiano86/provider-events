<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class NavigationContext
{
    public function __construct(public string $destination)
    {
        if (! preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $destination)) {
            throw new \InvalidArgumentException;
        }
    }
}
