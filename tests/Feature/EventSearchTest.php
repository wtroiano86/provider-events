<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Classroom;
use WTroiano\ProviderEvents as P;

beforeEach(function (): void {
    registerClassroom();
});

it('pages only permitted pairs at tied timestamps without reading evidence', function (): void {
    $this->freezeTime();
    app(P\Registry::class)->register(new P\Integration('second', Classroom::class, Classroom::class, P\Mode::Immediate));
    $a = new P\Scope('t', 'a');
    $b = new P\Scope('t', 'b');
    foreach (['classroom', 'second'] as $key) {
        foreach ([$a, $b, null, new P\Scope('other', 'a')] as $scope) {
            sendEvent(scope: $scope, key: $key);
        }
    }
    $pairs = [new P\StatusQuery('classroom', $a), new P\StatusQuery('second', $b)];
    $events = app(P\Events::class);
    DB::enableQueryLog();
    $first = $events->search(new P\EventSearch($pairs, limit: 1));
    $second = $events->search(new P\EventSearch(array_reverse($pairs), limit: 1, cursor: $first->nextCursor));
    expect($first->items)->toHaveCount(1)
        ->and($first->nextCursor)->not->toBeNull()
        ->and($second->nextCursor)->toBeNull()
        ->and($second->items)->toHaveCount(1)
        ->and($first->items[0]->summary->id)->toBeGreaterThan($second->items[0]->summary->id)
        ->and(array_column([...$first->items, ...$second->items], 'integration'))->toEqualCanonicalizing(['classroom', 'second'])
        ->and(json_encode([$first, $second]))->not->toContain('lesson-7', 'enrollment-54', 'checkin-781', 'attendance-1')
        ->and(DB::getQueryLog())->toHaveCount(2)
        ->and(substr_count(DB::getQueryLog()[0]['query'], 'limit 2'))->toBe(3)
        ->and(json_encode(DB::getQueryLog()))->not->toContain('payload', 'offset', 'fingerprint')
        ->and(fn () => $events->search(new P\EventSearch([$pairs[0]], cursor: $first->nextCursor)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $events->search(new P\EventSearch($pairs, kind: 'other', cursor: $first->nextCursor)))->toThrow(InvalidArgumentException::class);
    $page = $events->search(new P\EventSearch($pairs, integration: 'classroom', tenant: 't', account: 'a'));
    expect($page->items)->toHaveCount(1)
        ->and($page->items[0]->scope)->toEqual($a)
        ->and($events->search(new P\EventSearch($pairs, integration: 'second', account: 'a'))->items)->toBe([])
        ->and($events->search(new P\EventSearch($pairs, tenant: 'other'))->items)->toBe([]);
});

it('combines exact identity, processing, time and retained conflict filters and reuses receipt history', function (): void {
    $this->freezeTime();
    sendEvent();
    sendEvent();
    sendEvent(attendance(['session' => 'different']));
    sendEvent(attendance(['session' => 'another']));
    sendEvent(attendance(id: 'other'));
    $events = app(P\Events::class);
    $pairs = [new P\StatusQuery('classroom')];
    $page = $events->search(new P\EventSearch($pairs, externalId: 'checkin-781', activityId: 'enrollment-54',
        kind: 'attendance.recorded', status: P\Status::Completed, decision: P\DecisionType::Applied,
        receivedFrom: now()->toImmutable(), receivedBefore: now()->addSecond()->toImmutable(), technicalFailure: false, hasConflicts: true));
    expect($page->items)->toHaveCount(1);
    $item = $page->items[0];
    $id = $item->summary->id;
    $lookup = new P\EventLookup('classroom', $id);
    $detail = $events->details($lookup);
    expect($detail->event)->toEqual($item)
        ->and($detail->event->summary)->toEqual($events->find($lookup))
        ->and($detail->event->occurredAt->format('H:i'))->toBe('14:30')
        ->and($detail->reference)->toBe('attendance-1')
        ->and($detail->technicalRetryEligible)->toBeFalse()
        ->and($detail->activityKey)->toHaveLength(64)
        ->and($events->byKey(new P\EventKeyLookup('classroom', $detail->eventKey)))->toEqual($item->summary)
        ->and($events->details(new P\EventLookup('classroom', $id, new P\Scope('other'))))->toBeNull()
        ->and($events->search(new P\EventSearch($pairs, id: $id))->items)->toEqual([$item])
        ->and($events->search(new P\EventSearch($pairs, hasConflicts: false))->items)->toHaveCount(1)
        ->and($events->resume(new P\ResumeEvent('classroom', $id, $item->summary->revision, technicalOnly: true))->outcome)->toBe(P\MutationOutcome::Ineligible);
    foreach ([['externalId' => 'CHECKIN-781'], ['activityId' => 'other'], ['kind' => 'Attendance.recorded'],
        ['status' => P\Status::Held], ['decision' => P\DecisionType::Ignored], ['reason' => 'missing'],
        ['receivedBefore' => now()->toImmutable()], ['receivedFrom' => now()->addMicrosecond()->toImmutable()]] as $filter) {
        expect($events->search(new P\EventSearch($pairs, ...$filter))->items)->toBe([]);
    }
    $history = app(P\Receipts::class)->forEvent(new P\ReceiptQuery('classroom', $id));
    expect(array_column($history->items, 'disposition'))->toEqualCanonicalizing([
        P\Disposition::Original, P\Disposition::Duplicate, P\Disposition::Conflict, P\Disposition::Conflict,
    ]);
});

it('rejects unsafe searches before reading', function (): void {
    $pairs = [new P\StatusQuery('classroom')];
    expect(fn (): P\EventSearch => new P\EventSearch([]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): P\EventSearch => new P\EventSearch(array_fill(0, 101, $pairs[0])))->toThrow(InvalidArgumentException::class)
        ->and(fn (): P\EventSearch => new P\EventSearch([null]))->toThrow(TypeError::class)
        ->and(fn (): P\EventSearch => new P\EventSearch($pairs, limit: 101))->toThrow(InvalidArgumentException::class)
        ->and(fn (): P\EventSearch => new P\EventSearch($pairs, receivedFrom: new DateTimeImmutable('tomorrow'), receivedBefore: new DateTimeImmutable))->toThrow(InvalidArgumentException::class);
});

it('requires authorization before lookup and redacts ordinary and held evidence before returning it', function (): void {
    sendEvent();
    sendEvent(attendance(version: 2, id: 'held'));
    $events = app(P\Events::class);
    $inspector = app(P\EventInspector::class);
    $lookup = new P\EventLookup('classroom', $events->search(new P\EventSearch([new P\StatusQuery('classroom')], status: P\Status::Completed))->items[0]->summary->id);
    $held = new P\EventLookup('classroom', $events->held(new P\ReviewQuery('classroom'))->items[0]->id);
    DB::enableQueryLog();
    expect(fn () => $inspector->inspect($lookup))->toThrow(AuthorizationException::class);
    $policy = new class implements P\Contracts\EventEvidencePolicy
    {
        public bool $allow = false;

        public function authorize(P\EventLookup $input): void
        {
            if (! $this->allow) {
                throw new AuthorizationException;
            }
        }

        public function redact(P\EventLookup $input, P\ProviderEvent $event): array
        {
            return ['external' => $event->eventId, 'activity' => $event->activityId];
        }
    };
    app()->instance(P\Contracts\EventEvidencePolicy::class, $policy);
    expect(fn () => $inspector->inspect($held))->toThrow(AuthorizationException::class)
        ->and(DB::getQueryLog())->toBe([]);
    $policy->allow = true;
    $result = $inspector->inspect($lookup);
    expect($result->availability)->toBe(P\EvidenceAvailability::Available)
        ->and($result->fields)->toBe(['external' => 'checkin-781', 'activity' => 'enrollment-54'])
        ->and(fn (): string|false => json_encode($result))->toThrow(LogicException::class)
        ->and(fn (): string => serialize($result))->toThrow(LogicException::class)
        ->and($inspector->inspect(new P\EventLookup('classroom', $held->id, new P\Scope('other'))))->toBeNull();
    $this->travel(32)->days();
    Artisan::call('provider-events:prune --execute');
    expect($inspector->inspect($lookup)->availability)->toBe(P\EvidenceAvailability::Expired)
        ->and($inspector->inspect($held)->fields['external'])->toBe('held');
    $row = DB::table('provider_events')->where('id', $held->id);
    $row->update(['payload' => 'corrupt']);

    expect($inspector->inspect($held)->availability)->toBe(P\EvidenceAvailability::Unreadable);
    $row->update(['payload' => null]);
    expect($inspector->inspect($held)->availability)->toBe(P\EvidenceAvailability::Unavailable);
});

it('distinguishes scheduled failures, exhausted attempts and application holds with the same reason', function (): void {
    $events = app(P\Events::class);
    $pairs = [new P\StatusQuery('classroom')];
    $handler = app(Classroom::class);
    $handler->effect = static fn (): never => throw new RuntimeException;
    sendEvent(attendance(id: 'scheduled'));
    config(['provider-events.processing.max_attempts' => 1]);
    sendEvent(attendance(id: 'exhausted'));
    $handler->effect = static fn (): P\Decision => P\Decision::held('attempts_exhausted');
    sendEvent(attendance(id: 'review'));
    $technical = $events->search(new P\EventSearch($pairs, technicalFailure: true));
    $review = $events->search(new P\EventSearch($pairs, reason: 'attempts_exhausted', technicalFailure: false));
    expect($technical->items)->toHaveCount(2)
        ->and($review->items)->toHaveCount(1);
    $hold = $review->items[0]->summary;
    expect($hold->decision)->toBe(P\DecisionType::Held);
    foreach ([$hold, ...array_column($technical->items, 'summary')] as $summary) {
        $lookup = new P\EventLookup('classroom', $summary->id);
        $retry = new P\ResumeEvent('classroom', $summary->id, $summary->revision, technicalOnly: true);
        if ($summary->status === P\Status::Held && $summary->decision === null) {
            expect($events->details($lookup)->technicalRetryEligible)->toBeTrue();
            $row = DB::table('provider_events')->where('id', $summary->id);
            $row->update(['lease_token' => 'active']);
            expect($events->resume($retry)->outcome)->toBe(P\MutationOutcome::Ineligible);
            $row->update(['lease_token' => null, 'payload' => 'corrupt']);

            expect($events->details($lookup)->technicalRetryEligible)->toBeFalse()
                ->and($events->resume($retry)->outcome)->toBe(P\MutationOutcome::Ineligible);

            continue;
        }
        expect($events->details($lookup)->technicalRetryEligible)->toBeFalse()
            ->and($events->resume($retry)->outcome)->toBe(P\MutationOutcome::Ineligible);
    }

    Queue::fake();
    expect($events->resume(new P\ResumeEvent('classroom', $hold->id, $hold->revision))->outcome)->toBe(P\MutationOutcome::Changed);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
});

it('allows only one competing technical retry or dismissal on independent connections', function (bool $dismiss): void {
    config(['provider-events.processing.max_attempts' => 1]);
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException;
    sendEvent();
    $held = app(P\Events::class)->held(new P\ReviewQuery('classroom'))->items[0];
    $retry = new P\ResumeEvent('classroom', $held->id, $held->revision, technicalOnly: true);
    $file = tempnam(sys_get_temp_dir(), 'retry-');
    try {
        DB::statement('VACUUM INTO ?', [$file]);
        foreach (['first', 'peer'] as $name) {
            config(['database.connections.'.$name => ['driver' => 'sqlite', 'database' => $file], 'provider-events.connection' => $name]);
            $services[$name] = app(P\Events::class);
        }
        $first = $services['first'];
        $peer = $services['peer'];
        config(['provider-events.connection' => 'first']);
        Queue::fake();
        $lookup = new P\EventLookup('classroom', $held->id);
        $before = $first->details($lookup);
        $winner = null;
        // Interleave the peer after the first request's snapshot and before its write lock.
        DB::listen(static function (QueryExecuted $query) use ($peer, $retry, $dismiss, &$winner): void {
            if (! $winner instanceof P\MutationResult && $query->connectionName === 'first' && str_starts_with($query->sql, 'select')) {
                $winner = $dismiss
                    ? $peer->dismiss(new P\DismissEvent('classroom', $retry->eventId, $retry->expectedRevision, 'closed'))
                    : $peer->resume($retry);
            }
        });
        expect($first->resume($retry)->outcome)->toBe(P\MutationOutcome::Stale)
            ->and($winner->outcome)->toBe(P\MutationOutcome::Changed);
        $after = $first->details($lookup);
        expect($after->eventKey)->toBe($before->eventKey)
            ->and($after->event->summary->attempts)->toBe(1)
            ->and($after->event->summary->revision)->toBe($held->revision + 1)
            ->and($after->event->summary->status)->toBe($dismiss ? P\Status::Dismissed : P\Status::Pending)
            ->and($after->technicalRetryEligible)->toBeFalse()
            ->and($first->resume(new P\ResumeEvent('classroom', $held->id, $held->revision + 1, technicalOnly: true))->outcome)->toBe(P\MutationOutcome::Ineligible);
        sendEvent();
        expect(DB::connection('first')->table('provider_events')->count())->toBe(1)
            ->and(DB::connection('first')->table('provider_event_receipts')->where('disposition', 'duplicate')->count())->toBe(1);
        if ($dismiss) {
            Queue::assertNothingPushed();
        } else {
            expect($after->cycleAttempts)->toBe(0);
            Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
        }
    } finally {
        config(['provider-events.connection' => null]);
        DB::purge('first');
        DB::purge('peer');
        unlink($file);
    }
})->with([true, false]);
