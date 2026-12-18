<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Operations;

use Illuminate\Database\Query\Builder;
use WTroiano\ProviderEvents\ConflictStatus;
use WTroiano\ProviderEvents\Disposition;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Support\Time;
use WTroiano\ProviderEvents\Status;
use WTroiano\ProviderEvents\StatusReport;

final readonly class Reports
{
    public function __construct(private Store $store, private Retention $retention) {}

    /** @internal */
    public function report(?string $scope = null): StatusReport
    {
        $events = $this->store->events();
        $receipts = $this->store->receipts();
        if ($scope !== null) {
            $events->where('scope_key', $scope);
            $receipts->whereIn('provider_event_id', (clone $events)->select('id'));
        }
        $now = Time::now();
        $holds = $this->counts((clone $events)->where('status', 'held'), 'reason');
        $oldest = (clone $events)->where('status', 'pending')->min('received_at');
        $mean = (clone $events)->where('status', 'completed')->avg($this->store->db->raw('completed_at - received_at'));

        return new StatusReport(
            $this->counts($events, 'status', Status::cases()),
            $this->counts($receipts, 'disposition', Disposition::cases()),
            $holds,
            $this->counts($receipts, 'conflict_status', ConflictStatus::cases()),
            (clone $events)->where('status', 'held')
                ->whereNull('decision')
                ->where('reason', 'attempts_exhausted')
                ->count(),
            (clone $events)->where('status', 'processing')->where('lease_expires_at', '<=', $now)->count(),
            ! is_numeric($oldest) ? null : intdiv($now - (int) $oldest, 1000000),
            $mean === null ? null : (float) $mean / 1000,
            $this->retention->status($now, $scope),
        );
    }

    /**
     * @param  'status'|'disposition'|'conflict_status'|'reason'  $column
     * @param  list<Status|Disposition|ConflictStatus>  $cases
     * @return array<string,int>
     */
    private function counts(Builder $query, string $column, array $cases = []): array
    {
        $result = array_fill_keys(array_column($cases, 'value'), 0);
        // MySQL's default collation folds case even for distinct machine codes.
        $group = $column === 'reason' && $this->store->db->getDriverName() === 'mysql' ? 'CAST(reason AS BINARY)' : $column;
        foreach ((clone $query)->whereNotNull($column)->groupByRaw($group)->selectRaw($group.' as bucket, count(*) as total')->get() as $row) {
            $key = is_string($row->bucket) ? $row->bucket : throw new \UnexpectedValueException;
            $result[$key] = is_numeric($row->total) ? (int) $row->total : throw new \UnexpectedValueException;
        }

        return $result;
    }
}
