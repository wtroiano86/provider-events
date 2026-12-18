<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum Status: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Held = 'held';
    case Dismissed = 'dismissed';
}
