<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum Outcome: string
{
    case Accepted = 'accepted';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
    case Navigation = 'navigation';
    case Rejected = 'rejected';
    case Forbidden = 'forbidden';
    case Unavailable = 'unavailable';
}
