<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum DecisionType: string
{
    case Applied = 'applied';
    case Ignored = 'ignored';
    case Rejected = 'rejected';
    case Held = 'held';
}
