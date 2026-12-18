<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

enum Disposition: string
{
    case Original = 'original';
    case Duplicate = 'duplicate';
    case Conflict = 'conflict';
}
