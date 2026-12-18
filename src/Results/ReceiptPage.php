<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ReceiptPage
{
    /** @param list<ReceiptSummary> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
