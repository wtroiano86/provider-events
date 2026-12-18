<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Context
{
    public function __construct(
        public string $integration,
        public Scope $scope,
        public Channel $channel,
        public Mode $mode,
    ) {}
}
