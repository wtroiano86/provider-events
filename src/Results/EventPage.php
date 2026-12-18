<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventPage
{
    /** @param list<EventSummary> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
