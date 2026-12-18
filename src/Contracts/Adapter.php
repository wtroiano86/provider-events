<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Contracts;

use WTroiano\ProviderEvents\AdapterRequest;
use WTroiano\ProviderEvents\Inbound;

interface Adapter
{
    public function parse(AdapterRequest $input): Inbound;
}
