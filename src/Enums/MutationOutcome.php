<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum MutationOutcome: string
{
    case Changed = 'changed';
    case NotFound = 'not_found';
    case Stale = 'stale';
    case Ineligible = 'ineligible';
}
