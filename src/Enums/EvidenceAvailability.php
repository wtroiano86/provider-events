<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum EvidenceAvailability: string
{
    case Available = 'available';
    case Expired = 'expired';
    case Unreadable = 'unreadable';
}
