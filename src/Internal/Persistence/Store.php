<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Persistence;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Scope;

final readonly class Store
{
    public function __construct(public Connection $db) {}

    public function guard(): void
    {
        if ($this->db->getPdo()->getAttribute(\PDO::ATTR_ERRMODE) !== \PDO::ERRMODE_EXCEPTION) {
            throw new \LogicException('Provider Events requires PDO exception mode');
        }
        if ($this->db->transactionLevel() > 0 || $this->db->getPdo()->inTransaction()) {
            throw new \LogicException('A top-level transaction is required');
        }
    }

    /** @param array<string,int|string|null> $values */
    public function insertOne(Builder $query, array $values): void
    {
        // A successful statement can still insert zero rows, e.g. a skipped trigger.
        $sql = $query->getGrammar()->compileInsert($query, [$values]);
        if ($this->db->affectingStatement($sql, array_values($values)) !== 1) {
            throw new \RuntimeException('Expected one inserted row');
        }
    }

    public function events(): Builder
    {
        return $this->db->table('provider_events')->useWritePdo();
    }

    public function eventsForUpdate(): Builder
    {
        return $this->lockForUpdate($this->events());
    }

    public function lockForUpdate(Builder $query): Builder
    {
        // SQLite ignores FOR UPDATE. Reserve the writer before the first read
        // so competing deferred transactions never have to upgrade a read lock.
        if ($this->db->getDriverName() === 'sqlite') {
            $this->events()->whereRaw('0 = 1')->update(['status' => 'processing']);
        }

        return $query->lockForUpdate();
    }

    public function receipts(): Builder
    {
        return $this->db->table('provider_event_receipts')->useWritePdo();
    }

    public function scoped(string $integration, ?Scope $scope): Builder
    {
        return $this->events()->where('scope_key', Codec::key($integration, $scope));
    }

    public function joined(string $integration, ?Scope $scope): Builder
    {
        return $this->receipts()->join(
            'provider_events as e',
            'e.id',
            '=',
            'provider_event_receipts.provider_event_id',
        )->where('e.scope_key', Codec::key($integration, $scope));
    }

    public static function emit(object $event): void
    {
        try {
            Event::dispatch($event);
        } catch (\Throwable) {
            self::warn('listener');
        }
    }

    public static function warn(string $operation): void
    {
        try {
            Log::warning('Provider Events failure', ['operation' => $operation]);
        } catch (\Throwable) {
        }
    }
}
