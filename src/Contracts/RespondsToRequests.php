<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Contracts;

use Symfony\Component\HttpFoundation\Response;
use WTroiano\ProviderEvents\Result;

interface RespondsToRequests
{
    public function respond(Result $result): Response;
}
