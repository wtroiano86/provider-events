<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

final readonly class Inbound
{
    private function __construct(
        public Outcome $outcome,
        public ?ProviderEvent $event = null,
        public ?NavigationContext $navigation = null,
        public ?string $reason = null,
    ) {
        if ($reason !== null) {
            Internal\Support\Guard::code($reason);
        }
    }

    public static function event(ProviderEvent $event): self
    {
        return new self(Outcome::Accepted, $event);
    }

    public static function navigation(?NavigationContext $navigation = null): self
    {
        return new self(Outcome::Navigation, navigation: $navigation);
    }

    public static function rejected(string $reason): self
    {
        return new self(Outcome::Rejected, reason: $reason);
    }

    public static function forbidden(string $reason): self
    {
        return new self(Outcome::Forbidden, reason: $reason);
    }
}
