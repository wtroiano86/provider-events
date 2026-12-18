<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Persistence;

use Illuminate\Database\Query\Builder;
use WTroiano\ProviderEvents\EventSearch;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Support\Time;

final class Search
{
    /** @return array<string,array<string,string>> */
    public static function keys(EventSearch $input): array
    {
        $keys = [];
        foreach ($input->authorized as $pair) {
            if (($input->integration !== null && $pair->integration !== $input->integration)
                || ($input->tenant !== null && $pair->scope?->tenant !== $input->tenant)
                || ($input->account !== null && $pair->scope?->account !== $input->account)) {
                continue;
            }
            $scope = Codec::key($pair->integration, $pair->scope);
            $keys[$scope] = ['scope_key' => $scope];
            if ($input->externalId !== null) {
                $keys[$scope]['event_key'] = Codec::key($pair->integration, $pair->scope, 'event', $input->externalId);
            }
            if ($input->activityId !== null) {
                $keys[$scope]['activity_key'] = Codec::key($pair->integration, $pair->scope, 'activity', $input->activityId);
            }
        }
        ksort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * Limit each ordered index scan before merging scopes. A single IN
     * predicate can require sorting the full history of every scope.
     *
     * @param  array<string,array<string,string>>  $keys
     */
    public static function merge(Builder $ordered, array $keys): Builder
    {
        if (count($keys) <= 1) {
            return $keys === [] ? $ordered->whereRaw('0 = 1') : $ordered->where(array_first($keys));
        }
        $union = null;
        foreach ($keys as $conditions) {
            $branch = $ordered->newQuery()->fromSub((clone $ordered)->where($conditions), 'scoped_events');
            $union = $union instanceof Builder ? $union->unionAll($branch) : $branch;
        }

        return $ordered->newQuery()->useWritePdo()->fromSub($union, 'matches')
            ->orderByDesc('received_at')->orderByDesc('id')->limit($ordered->limit);
    }

    public static function query(Store $store, EventSearch $input): Builder
    {
        $query = $store->events();
        foreach (['id' => $input->id, 'status' => $input->status?->value, 'decision' => $input->decision?->value,
            'kind' => $input->kind, 'reason' => $input->reason] as $column => $value) {
            if ($value !== null) {
                $exact = $column;
                if (in_array($column, ['kind', 'reason'], true)) {
                    $exact = $store->db->getDriverName() === 'mysql' ? 'CAST('.$column.' AS BINARY)' : $column;
                }
                $query->whereRaw($exact.' = ?', [$value]);
            }
        }
        if ($input->receivedFrom instanceof \DateTimeImmutable) {
            $query->where('received_at', '>=', Time::micros($input->receivedFrom));
        }
        if ($input->receivedBefore instanceof \DateTimeImmutable) {
            $query->where('received_at', '<', Time::micros($input->receivedBefore));
        }
        if ($input->technicalFailure !== null) {
            $query->where(static fn (Builder $q): Builder => $q->whereNull('decision')->whereNotNull('reason')
                ->whereIn('status', ['held', 'pending'])
                ->whereIn('reason', ['handler_failed', 'lease_expired', 'attempts_exhausted']),
                boolean: $input->technicalFailure ? 'and' : 'and not');
        }
        if ($input->hasConflicts !== null) {
            $query->whereExists($store->receipts()->select('id')->whereColumn('provider_event_id', 'provider_events.id')
                ->where('disposition', 'conflict'), not: ! $input->hasConflicts);
        }

        return $query;
    }
}
