<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Contracts;

use WTroiano\ProviderEvents\Decision;
use WTroiano\ProviderEvents\Delivery;

interface Handler
{
    public function handle(Delivery $delivery): Decision;
}
