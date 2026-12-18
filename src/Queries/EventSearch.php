<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use WTroiano\ProviderEvents\Internal\Support\Guard;

final readonly class EventSearch
{
    /** @var non-empty-list<StatusQuery> */
    public array $authorized;

    /** @param array<array-key,StatusQuery> $authorized Exact integration and scope pairs supplied by the host. */
    public function __construct(
        array $authorized,
        public ?string $integration = null,
        public ?string $tenant = null,
        public ?string $account = null,
        public ?string $id = null,
        public ?string $externalId = null,
        public ?string $activityId = null,
        public ?string $kind = null,
        public ?Status $status = null,
        public ?DecisionType $decision = null,
        public ?string $reason = null,
        public ?\DateTimeImmutable $receivedFrom = null,
        public ?\DateTimeImmutable $receivedBefore = null,
        public ?bool $technicalFailure = null,
        public ?bool $hasConflicts = null,
        public int $limit = 50,
        public ?string $cursor = null,
    ) {
        if ($limit < 1 || $limit > 100 || $authorized === [] || count($authorized) > 100
            || ($receivedFrom instanceof \DateTimeImmutable && $receivedBefore instanceof \DateTimeImmutable && $receivedFrom >= $receivedBefore)) {
            throw new \InvalidArgumentException;
        }
        $this->authorized = array_map(static fn (StatusQuery $pair): StatusQuery => $pair, array_values($authorized));
        Guard::label($integration);
        Guard::label($tenant);
        Guard::label($account);
        if ($id !== null) {
            Guard::id($id);
        }
        foreach ([$externalId, $activityId] as $identifier) {
            if ($identifier !== null) {
                Guard::identifier($identifier);
            }
        }
        if ($kind !== null) {
            Guard::text($kind, 150);
        }
        if ($reason !== null) {
            Guard::code($reason);
        }
    }
}
