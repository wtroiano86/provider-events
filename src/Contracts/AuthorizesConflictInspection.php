<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Contracts;

use WTroiano\ProviderEvents\ConflictComparison;

interface AuthorizesConflictInspection
{
    public function authorize(ConflictComparison $input): void;
}
