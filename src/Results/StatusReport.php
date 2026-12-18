<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class StatusReport implements \JsonSerializable
{
    /** @param array<string,int> $statuses
     * @param array<string,int> $dispositions
     * @param array<array-key,int> $holdReasons
     * @param array<string,int> $conflictStatuses
     * @param array<string,PruningStatus> $pruning */
    public function __construct(
        public array $statuses,
        public array $dispositions,
        public array $holdReasons,
        public array $conflictStatuses,
        public int $exhaustedHolds,
        public int $expiredLeases,
        public ?int $oldestPendingAgeSeconds,
        public ?float $meanCompletionLatencyMs,
        public array $pruning,
    ) {}

    public function jsonSerialize(): \stdClass
    {
        // Numeric codes are valid, even when PHP treats the keys as list indexes.
        return (object) (['holdReasons' => (object) $this->holdReasons] + get_object_vars($this));
    }
}
