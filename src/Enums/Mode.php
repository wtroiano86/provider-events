<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum Mode: string
{
    case Queued = 'queued';
    case Immediate = 'immediate';
    case NavigationOnly = 'navigation_only';
}
