<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class EventEvidence implements \JsonSerializable
{
    /** @param array<string,mixed>|null $fields */
    public function __construct(public EvidenceAvailability $availability, public ?array $fields = null) {}

    public function jsonSerialize(): never
    {
        throw new \LogicException('Event evidence requires explicit presentation');
    }

    public function __serialize(): never
    {
        throw new \LogicException('Event evidence requires explicit presentation');
    }
}
