<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use WTroiano\ProviderEvents\Contracts\AuthorizesConflictInspection;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;

final class ConflictInspector
{
    public function compare(ConflictComparison $input): ?EvidenceComparison
    {
        if (! Container::getInstance()->bound(AuthorizesConflictInspection::class)) {
            throw new AuthorizationException;
        }
        Container::getInstance()->make(AuthorizesConflictInspection::class)->authorize($input);
        $row = Record::from(Container::getInstance()->make(Store::class)->joined($input->integration, $input->scope)->where('provider_event_receipts.id', $input->receiptId)->where('disposition', 'conflict')->first([
            'e.event_key',
            'e.integration',
            'e.tenant',
            'e.account',
            'e.storage_version',
            'e.version as original_version',
            'e.fingerprint as original_digest',
            'e.payload as original_payload',
            'e.status',
            'e.payload_expires_at',
            'provider_event_receipts.version',
            'provider_event_receipts.payload',
            'provider_event_receipts.fingerprint',
        ]));
        if (! $row instanceof Record) {
            return null;
        }
        $a = Codec::read($row, joinedOriginal: true);
        $b = Codec::read($row);
        $expired = $row->original_payload === null && $row->payload_expires_at === null && in_array($row->status, ['completed', 'dismissed'], true);

        return new EvidenceComparison(
            $row->original_version,
            $row->version,
            $a instanceof ProviderEvent ? EvidenceAvailability::Available : ($expired ? EvidenceAvailability::Expired : EvidenceAvailability::Unreadable),
            $b instanceof ProviderEvent ? EvidenceAvailability::Available : EvidenceAvailability::Unreadable,
            $a,
            $b,
            $a instanceof ProviderEvent && $b instanceof ProviderEvent ? $this->changes($a, $b) : null,
        );
    }

    /** @return list<string> */
    private function changes(ProviderEvent $a, ProviderEvent $b): array
    {
        $paths = [];
        if ($a->kind !== $b->kind) {
            $paths[] = '/kind';
        }
        if ($a->activityId !== $b->activityId) {
            $paths[] = '/activityId';
        }
        if ($a->occurredAt?->format('U.u') !== $b->occurredAt?->format('U.u')) {
            $paths[] = '/occurredAt';
        }
        foreach (array_keys($a->facts + $b->facts) as $key) {
            if (! array_key_exists($key, $a->facts) || ! array_key_exists($key, $b->facts) || $a->facts[$key] !== $b->facts[$key]) {
                $paths[] = '/facts/'.strtr($key, ['~' => '~0', '/' => '~1']);
            }
        }
        sort($paths, SORT_STRING);

        return $paths;
    }
}
