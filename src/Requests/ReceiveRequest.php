<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Http\Request;

final readonly class ReceiveRequest
{
    public function __construct(
        public Request $request,
        public string $integration,
        public ?Scope $scope = null,
    ) {}
}
