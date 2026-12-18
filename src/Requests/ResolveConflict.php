<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ResolveConflict
{
    public function __construct(
        public string $integration,
        public string $receiptId,
        public ?Scope $scope = null,
        public ?string $reason = null,
        public ?string $reviewerReference = null,
    ) {
        Internal\Support\Guard::text($integration, 100);
        Internal\Support\Guard::id($receiptId);
        if ($reason !== null) {
            Internal\Support\Guard::code($reason);
        }
        if ($reviewerReference !== null) {
            Internal\Support\Guard::text($reviewerReference, 255);
        }
    }
}
