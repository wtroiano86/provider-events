<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\Handler;

final class Registry
{
    /** @var array<string,Integration> */
    private array $definitions = [];

    public function register(Integration $integration): void
    {
        Internal\Support\Guard::text($integration->key, 100);
        $this->validateVersions($integration->supportedVersions);
        if (isset($this->definitions[$integration->key]) || $integration->callback === Mode::NavigationOnly || ! is_subclass_of($integration->adapter, Adapter::class) || ! is_subclass_of($integration->handler, Handler::class)) {
            throw new \InvalidArgumentException('Invalid or duplicate integration');
        }
        $this->definitions[$integration->key] = $integration;
    }

    /** @param array<array-key,mixed> $versions */
    private function validateVersions(array $versions): void
    {
        if (! array_is_list($versions) || $versions === []) {
            throw new \InvalidArgumentException;
        }
        $seen = [];
        foreach ($versions as $version) {
            if (! is_int($version) || $version < 1 || $version > 2147483647 || isset($seen[$version])) {
                throw new \InvalidArgumentException;
            }
            $seen[$version] = true;
        }
    }

    public function enabled(string $key): ?Integration
    {
        $item = $this->definitions[$key] ?? null;

        return $item?->enabled ? $item : null;
    }
}
