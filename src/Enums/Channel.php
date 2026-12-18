<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum Channel: string
{
    case Callback = 'callback';
    case BrowserReturn = 'browser_return';
}
