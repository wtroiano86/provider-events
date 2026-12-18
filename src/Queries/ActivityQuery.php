<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class ActivityQuery
{
    public function __construct(
        public string $integration,
        public string $activityId,
        public ?Scope $scope = null,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {
        Internal\Support\Guard::text($integration, 100);
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException;
        }
        Internal\Support\Guard::identifier($activityId);
    }
}
