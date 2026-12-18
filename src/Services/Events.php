<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Persistence\Pages;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Processing\Processor;
use WTroiano\ProviderEvents\Internal\Support\Time;

final readonly class Events
{
    public function __construct(private Store $store, private Processor $processor) {}

    public function find(EventLookup $input): ?EventSummary
    {
        $row = Record::from($this->store->scoped($input->integration, $input->scope)->where('id', $input->id)->first(Pages::EVENT));

        return $row instanceof Record ? Pages::event($row) : null;
    }

    public function byKey(EventKeyLookup $input): ?EventSummary
    {
        $row = Record::from($this->store->scoped($input->integration, $input->scope)->where('event_key', $input->eventKey)->first(Pages::EVENT));

        return $row instanceof Record ? Pages::event($row) : null;
    }

    public function held(ReviewQuery $input): EventPage
    {
        return Pages::page(
            $this->store->scoped($input->integration, $input->scope)->where('status', 'held'),
            $input->limit,
            $input->cursor,
        );
    }

    public function forActivity(ActivityQuery $input): EventPage
    {
        $key = Codec::key($input->integration, $input->scope, 'activity', $input->activityId);

        return Pages::page(
            $this->store->scoped($input->integration, $input->scope)->where('activity_key', $key),
            $input->limit,
            $input->cursor,
        );
    }

    public function resume(ResumeEvent $input): MutationResult
    {
        return $this->mutate($input);
    }

    public function dismiss(DismissEvent $input): MutationResult
    {
        return $this->mutate($input);
    }

    private function mutate(ResumeEvent|DismissEvent $input): MutationResult
    {
        $this->store->guard();
        $query = $this->store->scoped($input->integration, $input->scope)->where('id', $input->eventId);
        $row = Record::from((clone $query)->first($input instanceof ResumeEvent ? ['*'] : ['revision', 'status']));
        if (! $row instanceof Record) {
            return new MutationResult(MutationOutcome::NotFound);
        }
        if ($row->revision !== $input->expectedRevision) {
            return new MutationResult(MutationOutcome::Stale);
        }
        if ($row->status !== 'held') {
            return new MutationResult(MutationOutcome::Ineligible);
        }
        if ($input instanceof ResumeEvent && (! Codec::read($row) instanceof ProviderEvent || is_string($this->processor->handler($row)))) {
            return new MutationResult(MutationOutcome::Ineligible);
        }

        $changes = $this->store->db->transaction(function () use ($query, $input): ?array {
            $held = (clone $query)->where('revision', $input->expectedRevision)->where('status', 'held');
            $this->store->lockForUpdate(clone $held)->first(['id']);
            $now = Time::now();
            $values = $input instanceof ResumeEvent
                ? ['status' => 'pending', 'cycle_attempts' => 0, 'reason' => null] + Time::schedule($now)
                : [
                    'status' => 'dismissed',
                    'dismissal_reason' => $input->reason,
                    'dismissed_at' => $now,
                ] + Time::deadlines($now);
            $changed = $held->update($values + ['revision' => $input->expectedRevision + 1, 'decision' => null]);

            return $changed === 1 ? $values : null;
        }, 3);
        if ($changes === null) {
            return new MutationResult(MutationOutcome::Stale);
        }
        if (isset($changes['recover_at'])) {
            $this->processor->dispatchReserved($input->eventId, $changes['recover_at']);
        }

        return new MutationResult(MutationOutcome::Changed);
    }
}
