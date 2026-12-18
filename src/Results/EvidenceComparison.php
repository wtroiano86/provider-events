<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EvidenceComparison implements \JsonSerializable
{
    /** @param list<string>|null $changedFields */
    public function __construct(
        public int $originalVersion,
        public int $incomingVersion,
        public EvidenceAvailability $originalAvailability,
        public EvidenceAvailability $incomingAvailability,
        public ?ProviderEvent $original,
        public ?ProviderEvent $incoming,
        public ?array $changedFields,
    ) {}

    public function jsonSerialize(): never
    {
        throw new \LogicException('Conflict evidence requires explicit presentation');
    }

    public function __serialize(): never
    {
        throw new \LogicException('Conflict evidence requires explicit presentation');
    }
}
