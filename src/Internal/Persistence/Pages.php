<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Persistence;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use WTroiano\ProviderEvents\Channel;
use WTroiano\ProviderEvents\ConflictStatus;
use WTroiano\ProviderEvents\DecisionType;
use WTroiano\ProviderEvents\Disposition;
use WTroiano\ProviderEvents\EventListing;
use WTroiano\ProviderEvents\EventPage;
use WTroiano\ProviderEvents\EventSearch;
use WTroiano\ProviderEvents\EventSearchPage;
use WTroiano\ProviderEvents\EventSummary;
use WTroiano\ProviderEvents\Internal\Support\Guard;
use WTroiano\ProviderEvents\Internal\Support\Time;
use WTroiano\ProviderEvents\ReceiptPage;
use WTroiano\ProviderEvents\ReceiptSummary;
use WTroiano\ProviderEvents\Scope;
use WTroiano\ProviderEvents\Status;

final class Pages
{
    public const array EVENT = [
        'id',
        'status',
        'decision',
        'reason',
        'revision',
        'attempts',
        'received_at',
        'available_at',
        'completed_at',
        'dismissed_at',
        'dismissal_reason',
    ];

    public const array RECEIPT = [
        'provider_event_receipts.id',
        'provider_event_id',
        'channel',
        'disposition',
        'provider_event_receipts.reason',
        'provider_event_receipts.received_at',
        'provider_event_receipts.version',
        'conflict_status',
        'acknowledged_at',
        'resolved_at',
        'resolution_reason',
        'e.status',
        'e.version as original_version',
    ];

    public static function event(Record $row): EventSummary
    {
        return new EventSummary(
            $row->id,
            Status::from($row->status),
            $row->decision === null ? null : DecisionType::from($row->decision),
            $row->reason,
            $row->revision,
            $row->attempts,
            Time::date($row->received_at),
            Time::optional($row->available_at),
            Time::optional($row->completed_at),
            Time::optional($row->dismissed_at),
            $row->dismissal_reason,
        );
    }

    public static function receipt(Record $row): ReceiptSummary
    {
        return new ReceiptSummary(
            $row->id,
            $row->provider_event_id,
            Disposition::from($row->disposition),
            Channel::from($row->channel),
            $row->reason,
            Time::date($row->received_at),
            $row->version,
            $row->original_version,
            $row->conflict_status === null ? null : ConflictStatus::from($row->conflict_status),
            Time::optional($row->acknowledged_at),
            Time::optional($row->resolved_at),
            $row->resolution_reason,
            Status::from($row->status),
        );
    }

    /** @return ($receipts is true ? ReceiptPage : EventPage) */
    public static function page(Builder $query, int $limit, ?string $cursor, bool $receipts = false): EventPage|ReceiptPage
    {
        [$rows, $next] = self::rows($query, $limit, $cursor, $receipts ? self::RECEIPT : self::EVENT, $receipts);

        return $receipts ? new ReceiptPage(
            array_values($rows->map(static fn (\stdClass $row): ReceiptSummary => self::receipt(new Record($row)))->all()),
            $next,
        ) : new EventPage(
            array_values($rows->map(static fn (\stdClass $row): EventSummary => self::event(new Record($row)))->all()),
            $next,
        );
    }

    public static function listing(Record $row): EventListing
    {
        return new EventListing(
            self::event($row),
            $row->integration,
            new Scope($row->tenant, $row->account),
            $row->kind,
            $row->version,
            Time::optional($row->occurred_at),
        );
    }

    public static function search(Store $store, EventSearch $input): EventSearchPage
    {
        [$rows, $next] = self::rows(Search::query($store, $input), $input->limit, $input->cursor, [
            ...self::EVENT, 'integration', 'tenant', 'account', 'kind', 'version', 'occurred_at',
        ], keys: Search::keys($input));

        return new EventSearchPage(
            array_values($rows->map(static fn (\stdClass $row): EventListing => self::listing(new Record($row)))->all()),
            $next,
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string,array<string,string>>|null  $keys
     * @return array{Collection<int,\stdClass>, ?string}
     */
    private static function rows(Builder $query, int $limit, ?string $cursor, array $columns, bool $receipts = false, ?array $keys = null): array
    {
        $signature = [$query->toSql(), $query->getBindings()];
        if ($keys !== null) {
            $signature[] = $keys;
        }
        $filter = hash('sha256', json_encode($signature, JSON_THROW_ON_ERROR));
        $table = $receipts ? 'provider_event_receipts.' : 'provider_events.';
        $time = $table.'received_at';
        $id = $table.'id';
        if ($cursor !== null) {
            try {
                if (strlen($cursor) > 2048) {
                    throw new \InvalidArgumentException;
                }
                $decoded = base64_decode($cursor, true);
                if ($decoded === false || base64_encode($decoded) !== $cursor) {
                    throw new \InvalidArgumentException;
                }
                $data = json_decode(Crypt::decryptString($cursor), true, 4, JSON_THROW_ON_ERROR);
                if (! is_array($data) || ($data[0] ?? null) !== $filter || ! is_int($data[1] ?? null) || ! is_string($data[2] ?? null)) {
                    throw new \InvalidArgumentException;
                }
                Guard::id($data[2]);
            } catch (\Throwable) {
                throw new \InvalidArgumentException('Invalid cursor');
            }
            $query->where(static fn (Builder $q) => $q->where($time, '<', $data[1])->orWhere(static fn (Builder $q) => $q->where($time, $data[1])->where($id, '<', $data[2])));
        }
        $query->orderByDesc($time)->orderByDesc($id)->limit($limit + 1)->select($columns);
        $rows = ($keys === null ? $query : Search::merge($query, $keys))->get();
        $next = null;
        if ($rows->count() > $limit) {
            $rows->pop();
            $last = new Record($rows->last() ?? throw new \LogicException);
            $next = Crypt::encryptString(json_encode([$filter, $last->received_at, $last->id], JSON_THROW_ON_ERROR));
        }

        return [$rows, $next];
    }
}
