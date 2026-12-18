<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Http\Request;

final readonly class AdapterRequest
{
    public function __construct(public Request $request, public Context $context) {}
}
