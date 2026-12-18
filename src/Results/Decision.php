<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Decision
{
    private function __construct(
        public DecisionType $type,
        public ?string $reason = null,
        public ?string $reference = null,
    ) {
        if ($reason !== null) {
            Internal\Support\Guard::code($reason);
        }
        if ($reference !== null) {
            Internal\Support\Guard::text($reference, 255);
        }
    }

    public static function applied(?string $reference = null): self
    {
        return new self(DecisionType::Applied, reference: $reference);
    }

    public static function ignored(string $reason): self
    {
        return new self(DecisionType::Ignored, $reason);
    }

    public static function rejected(string $reason): self
    {
        return new self(DecisionType::Rejected, $reason);
    }

    public static function held(string $reason): self
    {
        return new self(DecisionType::Held, $reason);
    }
}
