<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use WTroiano\ProviderEvents\Internal\Persistence\Pages;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Support\Time;

final readonly class Receipts
{
    public function __construct(private Store $store) {}

    public function find(ReceiptLookup $input): ?ReceiptSummary
    {
        $row = Record::from($this->store->joined($input->integration, $input->scope)->where('provider_event_receipts.id', $input->id)->first(Pages::RECEIPT));

        return $row instanceof Record ? Pages::receipt($row) : null;
    }

    public function forEvent(ReceiptQuery $input): ReceiptPage
    {
        return Pages::page(
            $this->store->joined($input->integration, $input->scope)->where('provider_event_id', $input->eventId),
            $input->limit,
            $input->cursor,
            true,
        );
    }

    public function openConflicts(ReviewQuery $input): ReceiptPage
    {
        return Pages::page(
            $this->store->joined($input->integration, $input->scope)->whereIn('conflict_status', ['unresolved', 'acknowledged']),
            $input->limit,
            $input->cursor,
            true,
        );
    }

    public function acknowledgeConflict(ReceiptLookup $input): MutationResult
    {
        return $this->review($input);
    }

    public function resolveConflict(ResolveConflict $input): MutationResult
    {
        return $this->review($input);
    }

    private function review(ReceiptLookup|ResolveConflict $input): MutationResult
    {
        $this->store->guard();

        return $this->store->db->transaction(function () use ($input): MutationResult {
            $resolve = $input instanceof ResolveConflict;
            $query = $this->store->receipts()->where('id', $resolve ? $input->receiptId : $input->id)->whereIn(
                'provider_event_id',
                $this->store->scoped($input->integration, $input->scope)->select('id'),
            );
            $row = Record::from($this->store->lockForUpdate(clone $query)->first(['acknowledged_at', 'received_at']));
            if (! $row instanceof Record) {
                return new MutationResult(MutationOutcome::NotFound);
            }

            // Keep review history monotonic even if two operator clocks disagree.
            $now = max(Time::now(), $row->received_at, $row->acknowledged_at ?? $row->received_at);
            $changed = $query->where('disposition', 'conflict')->whereIn(
                'conflict_status',
                $resolve ? ['unresolved', 'acknowledged'] : ['unresolved'],
            )->update($resolve ? [
                'conflict_status' => 'resolved',
                'resolved_at' => $now,
                'resolution_reason' => $input->reason,
                'reviewer_reference' => $input->reviewerReference,
                'expires_at' => Time::expiry($now, 'receipt'),
            ] : ['conflict_status' => 'acknowledged', 'acknowledged_at' => $now]);

            return new MutationResult($changed === 1 ? MutationOutcome::Changed : MutationOutcome::Ineligible);
        }, 3);
    }
}
