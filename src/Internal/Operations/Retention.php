<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Operations;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\PruningStatus;

final readonly class Retention
{
    public const array ACTIONS = ['payload', 'receipt', 'identity'];

    public function __construct(private Store $store) {}

    private function due(string $action, int $now, ?string $scope): Builder
    {
        if ($action === 'receipt') {
            $query = $this->store->receipts();
            if ($scope !== null) {
                $query->whereIn('provider_event_id', $this->store->events()->select('id')->where('scope_key', $scope));
            }
        } else {
            $query = $this->store->events()->whereIn('status', ['completed', 'dismissed']);
            if ($scope !== null) {
                $query->where('scope_key', $scope);
            }
        }

        return $query->where($this->deadline($action), '<=', $now);
    }

    /** @return 'payload_expires_at'|'expires_at' */
    private function deadline(string $action): string
    {
        return $action === 'payload' ? 'payload_expires_at' : 'expires_at';
    }

    private function eligible(string $action, int $now, ?string $scope = null): Builder
    {
        $query = $this->due($action, $now, $scope);
        if ($action === 'receipt') {
            return $query->where(static fn (Builder $q) => $q->whereNull('conflict_status')->orWhere('conflict_status', 'resolved'));
        }
        $children = $this->store->receipts()->select('id')->whereColumn('provider_event_id', 'provider_events.id');
        if ($action === 'payload') {
            $children->whereIn('conflict_status', ['unresolved', 'acknowledged']);
        } else {
            $query->whereNull('payload')->whereNull('payload_expires_at');
        }

        return $query->whereNotExists($children);
    }

    /** @return array<string,PruningStatus> */
    public function status(int $now, ?string $scope): array
    {
        $result = [];
        foreach (self::ACTIONS as $action) {
            // Read all three metrics from the same statement snapshot.
            $deadline = $this->deadline($action);
            $metrics = $this->eligible($action, $now, $scope)
                ->selectRaw("count(*) as eligible, min($deadline) as oldest")
                ->selectSub($this->due($action, $now, $scope)->selectRaw('count(*)'), 'due')
                ->sole();
            $count = is_numeric($metrics->eligible) ? (int) $metrics->eligible : throw new \UnexpectedValueException;
            $due = is_numeric($metrics->due) ? (int) $metrics->due : throw new \UnexpectedValueException;
            $result[$action] = new PruningStatus(
                $count,
                is_numeric($metrics->oldest) ? intdiv($now - (int) $metrics->oldest, 1000000) : null,
                $due - $count,
            );
        }

        return $result;
    }

    private function rotation(bool $execute): int
    {
        $db = $this->store->db;
        $key = 'provider-events:prune:'.hash('sha256', json_encode([
            $db->getName(), $db->getDatabaseName(), $db->getTablePrefix(),
        ], JSON_THROW_ON_ERROR));
        $current = static function () use ($key): int {
            $index = array_search(Cache::get($key), self::ACTIONS, true);

            return $index === false ? 0 : $index;
        };
        if (! $execute) {
            return $current();
        }

        $this->store->guard();

        $lock = Cache::lock($key.':lock', 10);
        $lock->block(5);
        try {
            $start = $current();
            if (! Cache::forever($key, self::ACTIONS[($start + 1) % count(self::ACTIONS)])) {
                throw new \RuntimeException('Unable to reserve pruning order');
            }

            return $start;
        } finally {
            $lock->release();
        }
    }

    /** @return array<string,list<string>> */
    public function batch(int $limit, int $now, bool $execute = false): array
    {
        $actions = self::ACTIONS;
        if ($limit < count($actions)) {
            $start = $this->rotation($execute);
            $actions = [...array_slice($actions, $start), ...array_slice($actions, 0, $start)];
        }
        $batch = array_fill_keys($actions, []);
        while ($limit > 0 && $actions !== []) {
            $share = (int) max(1, floor($limit / count($actions)));
            foreach ($actions as $index => $action) {
                $take = min($limit, $share);
                $ids = $this->eligible($action, $now)->orderBy($this->deadline($action))->orderBy('id')->offset(count($batch[$action]))->limit($take)->pluck('id')->map(static fn (mixed $id): string => is_string($id) ? $id : throw new \UnexpectedValueException)->all();
                array_push($batch[$action], ...$ids);
                $limit -= count($ids);
                if (count($ids) < $take) {
                    unset($actions[$index]);
                }
                if ($limit === 0) {
                    break;
                }
            }
        }

        return $batch;
    }

    public function prune(string $action, string $id, int $now): bool
    {
        $this->store->guard();

        return $this->store->db->transaction(function () use ($action, $id, $now): bool {
            if ($action !== 'receipt' && ! $this->store->eventsForUpdate()->where('id', $id)->first(['id'])) {
                return false;
            }
            $query = $this->eligible($action, $now)->where('id', $id);

            return (bool) ($action === 'payload' ? $query->update(['payload' => null, 'payload_expires_at' => null]) : $query->delete());
        }, 3);
    }
}
