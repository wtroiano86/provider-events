<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventSearchPage
{
    /** @param list<EventListing> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
