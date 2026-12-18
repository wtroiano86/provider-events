<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum ConflictStatus: string
{
    case Unresolved = 'unresolved';
    case Acknowledged = 'acknowledged';
    case Resolved = 'resolved';
}
