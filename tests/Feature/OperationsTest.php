<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Classroom;
use WTroiano\ProviderEvents as P;

beforeEach(function (): void {
    registerClassroom();
});

it('rejects a bare limit without pruning or redispatching eligible work', function (): void {
    sendEvent();
    Queue::fake();
    sendEvent(attendance(id: 'pending'), browser: true);
    $this->travel(32)->days();
    $before = DB::table('provider_events')->orderBy('id')->get()->all();
    $prune = Artisan::call('provider-events:prune --execute --limit');
    $recover = Artisan::call('provider-events:recover --limit');
    expect([$prune, $recover])->toBe([2, 2])
        ->and(DB::table('provider_events')->orderBy('id')->get()->all())->toEqual($before)
        ->and(DB::table('provider_event_receipts')->count())->toBe(2);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
});

it('rejects unrepresentable deadlines during boot', function (string $key, mixed $value): void {
    config(['provider-events.'.$key => $value]);
    expect(fn () => new P\ProviderEventsServiceProvider(app())->boot())->toThrow(InvalidArgumentException::class);
})->with([
    ['retention.identity_days', PHP_INT_MAX],
    ['retention.receipt_days', PHP_INT_MAX],
    ['processing.lease', PHP_INT_MAX],
    ['processing.backoff', [1, PHP_INT_MAX]],
    ['processing.dispatch_grace', PHP_INT_MAX],
]);

it('rejects whitespace-only identifiers and routing labels without changing valid bytes', function (): void {
    $blank = "\u{2003}\u{00A0}";
    expect(sendEvent(attendance(id: $blank))->getStatusCode())->toBe(400)
        ->and(DB::table('provider_events')->count())->toBe(0)
        ->and(fn (): P\Scope => new P\Scope(tenant: $blank))->toThrow(InvalidArgumentException::class);
    sendEvent(attendance(id: $blank.'01'));
    sendEvent(attendance(id: '01'));
    expect(DB::table('provider_events')->count())->toBe(2);
});

it('checks backoff and grace together when scheduling recovery', function (): void {
    $this->freezeTime();
    $remaining = intdiv(PHP_INT_MAX - now()->getTimestamp() * 1000000, 1000000);
    config(['provider-events.processing.backoff' => [$remaining - 30]]);
    expect(fn () => new P\ProviderEventsServiceProvider(app())->boot())->toThrow(InvalidArgumentException::class);
});

it('reports exactly one operational hold after exhaustion and no transitions on repeats', function (): void {
    config(['provider-events.processing.max_attempts' => 2]);
    $notifications = [];
    Event::listen('WTroiano\ProviderEvents\Events\*', static function (string $name, array $args) use (&$notifications): void {
        $notifications[] = $args[0];
    });
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException('private failure');
    sendEvent();
    $this->travel(71)->seconds();
    Artisan::call('provider-events:recover');
    sendEvent();
    Artisan::call('provider-events:recover');
    expect(array_map(class_basename(...), $notifications))->toBe([
        'ProviderEventAccepted', 'ProviderEventProcessing', 'ProviderEventRetryScheduled', 'ProviderEventProcessing', 'ProviderEventHeld',
    ])->and(array_column($notifications, 'attempts'))->toBe([0, 1, 1, 2, 2])
        ->and(array_column($notifications, 'revision'))->toBe([0, 1, 2, 3, 4])
        ->and($notifications[4]->decision)->toBeNull()
        ->and($notifications[4]->reason)->toBe('attempts_exhausted')
        ->and(json_encode($notifications))->not->toContain('private failure', 'checkin-781', 'lesson-7');
});

it('protects evidence until the last open conflict is resolved and compares later receipts independently', function (): void {
    sendEvent();
    foreach (['first', 'second'] as $value) {
        expect(sendEvent(attendance(['session' => $value]))->getStatusCode())->toBe(409);
    }
    $receipts = app(P\Receipts::class);
    $conflicts = $receipts->openConflicts(new P\ReviewQuery('classroom'))->items;
    expect($conflicts)->toHaveCount(2);
    $this->travel(32)->days();
    foreach ($conflicts as $index => $receipt) {
        expect($receipts->resolveConflict(new P\ResolveConflict('classroom', $receipt->id))->outcome)->toBe(P\MutationOutcome::Changed);
        expect(Artisan::call('provider-events:prune --execute'))->toBe(0)
            ->and(DB::table('provider_events')->sole()->payload === null)->toBe($index === 1);
    }
    expect(sendEvent(attendance(['session' => 'late']))->getStatusCode())->toBe(409);
    $late = $receipts->openConflicts(new P\ReviewQuery('classroom'))->items[0];
    app()->instance(P\Contracts\AuthorizesConflictInspection::class, new class implements P\Contracts\AuthorizesConflictInspection
    {
        public function authorize(P\ConflictComparison $input): void {}
    });
    $comparison = app(P\ConflictInspector::class)->compare(new P\ConflictComparison('classroom', $late->id));
    expect($comparison->originalAvailability)->toBe(P\EvidenceAvailability::Expired)
        ->and($comparison->original)->toBeNull()
        ->and($comparison->incomingAvailability)->toBe(P\EvidenceAvailability::Available)
        ->and($comparison->incoming->facts)->toBe(['session' => 'late'])
        ->and($comparison->changedFields)->toBeNull();
});

it('drains mixed backlogs in bounded batches while protecting unresolved evidence', function (): void {
    $this->freezeTime();
    config(['provider-events.operations.batch_size' => 3]);
    foreach (range(1, 30) as $id) {
        sendEvent(attendance(id: (string) $id));
    }
    sendEvent();
    sendEvent(attendance([]));
    $this->travel(400)->days();
    $report = static fn (): array => app(P\Diagnostics::class)->status(new P\StatusQuery('classroom'))->pruning;
    $start = $report();
    expect($start['payload']->eligible)->toBe(30)
        ->and($start['payload']->blocked)->toBe(1)
        ->and($start['receipt']->eligible)->toBe(31)
        ->and($start['payload']->oldestOverdueSeconds)->toBe(370 * 86400);
    for ($i = 0; $i < 31; $i++) {
        $before = $report();
        expect(Artisan::call('provider-events:prune --execute'))->toBe(0);
        preg_match_all('/(\w+) examined=\d+ changed=(\d+) skipped=0 failed=0/', Artisan::output(), $matches);
        $changes = array_combine($matches[1], array_map(intval(...), $matches[2]));
        expect(array_sum($changes))->toBeGreaterThan(0)->toBeLessThanOrEqual(3);
        foreach ($before as $action => $metrics) {
            if ($metrics->eligible > 0) {
                expect($changes[$action])->toBeGreaterThan(0);
            }
        }
    }
    expect(DB::table('provider_events')->sole()->payload)->not->toBeNull()
        ->and(DB::table('provider_event_receipts')->sole()->conflict_status)->toBe('unresolved')
        ->and($report()['identity']->blocked)->toBe(1)
        ->and($report()['payload']->oldestOverdueSeconds)->toBeNull();
});

it('honors explicit array options and the configured default only when omitted', function (): void {
    config(['provider-events.operations.batch_size' => 2]);
    Queue::fake();
    foreach (['one', 'two', 'three'] as $id) {
        sendEvent(attendance(id: $id), browser: true);
    }
    $this->travel(61)->seconds();
    expect(Artisan::call('provider-events:recover', ['--limit' => 1]))->toBe(0);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 4);
    expect(Artisan::call('provider-events:recover'))->toBe(0);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 6);
});

it('rotates small pruning batches across a sustained mixed backlog without advancing on preview', function (int $limit): void {
    $this->freezeTime();
    foreach (range(1, 30) as $id) {
        sendEvent(attendance(id: (string) $id));
    }
    $this->travel(400)->days();
    expect(Artisan::call('provider-events:prune --execute --limit=20'))->toBe(0);
    $actions = ['payload', 'receipt', 'identity'];
    for ($round = 0; $round < 12; $round++) {
        $expected = array_slice([...$actions, ...$actions], $round % 3, $limit);
        foreach (['', '', ' --execute'] as $option) {
            expect(Artisan::call("provider-events:prune --limit=$limit".$option))->toBe(0);
            preg_match_all('/(\w+) examined=1 (?:eligible|changed)=1 skipped=0 failed=0/', Artisan::output(), $matches);
            expect($matches[1])->toBe($expected);
        }
    }
})->with([1, 2]);

it('fails a small pruning run without changing data if the rotation cannot be saved', function (): void {
    sendEvent();
    $this->travel(400)->days();
    config(['cache.default' => 'unwritable', 'cache.stores.unwritable' => ['driver' => 'null']]);
    expect(Artisan::call('provider-events:prune --execute --limit=1'))->toBe(1)
        ->and(DB::table('provider_events')->sole()->payload)->not->toBeNull()
        ->and(DB::table('provider_event_receipts')->count())->toBe(1);
});

it('keeps numeric and empty hold reason maps as JSON objects', function (): void {
    $expected = [];
    foreach ([null, '0', '1'] as $reason) {
        if ($reason !== null) {
            app(Classroom::class)->effect = static fn (): P\Decision => P\Decision::held($reason);
            sendEvent(attendance(id: 'item-'.$reason));
            $expected[$reason] = 1;
        }
        $report = app(P\Diagnostics::class)->status(new P\StatusQuery('classroom'));
        expect(Artisan::call('provider-events:status'))->toBe(0);
        foreach ([json_encode($report, JSON_THROW_ON_ERROR), Artisan::output()] as $json) {
            $counts = json_decode($json, flags: JSON_THROW_ON_ERROR)->holdReasons;
            expect($counts)->toBeInstanceOf(stdClass::class)
                ->and((array) $counts)->toEqual($expected);
        }
    }
});

it('preserves the full redispatch grace after a delayed reservation', function (): void {
    $this->freezeTime();
    Queue::fake();
    sendEvent(browser: true);
    $this->travel(61)->seconds();
    $wait = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$wait): void {
        if ($wait && str_starts_with($sql, 'update "provider_events" set "recover_at"')) {
            $wait = false;
            $this->travel(61)->seconds();
        }
    });
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('changed=1')
        ->and(DB::table('provider_events')->sole()->recover_at)->toBe(P\Internal\Support\Time::now() + 60000000);
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('changed=0');
    Queue::assertPushed(P\Internal\ProcessEvent::class, 2);
});

it('emits a committed processing notification even when evidence loading fails', function (): void {
    $history = [];
    Event::listen('WTroiano\ProviderEvents\Events\*', static function (string $name, array $args) use (&$history): void {
        $history[] = [class_basename($name), $args[0]->attempts, DB::transactionLevel()];
    });
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_starts_with($sql, 'select * from "provider_events" where "lease_token"')) {
            throw new RuntimeException('Post-claim read unavailable');
        }
    });
    expect(sendEvent()->getStatusCode())->toBe(200)
        ->and(DB::table('provider_events')->sole()->status)->toBe('processing')
        ->and(app(Classroom::class)->calls)->toBeEmpty();
    $this->travel(121)->seconds();
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and($history)->toBe([
            ['ProviderEventAccepted', 0, 0],
            ['ProviderEventProcessing', 1, 0],
            ['ProviderEventRetryScheduled', 1, 0],
        ]);
});

it('requires explicit presentation of authorized evidence', function (string $format): void {
    sendEvent();
    sendEvent(attendance(['sensitive' => 'private']));
    $id = app(P\Receipts::class)->openConflicts(new P\ReviewQuery('classroom'))->items[0]->id;
    app()->instance(P\Contracts\AuthorizesConflictInspection::class, new class implements P\Contracts\AuthorizesConflictInspection
    {
        public function authorize(P\ConflictComparison $input): void {}
    });
    $comparison = app(P\ConflictInspector::class)->compare(new P\ConflictComparison('classroom', $id));
    expect($comparison->incoming->facts['sensitive'])->toBe('private')
        ->and($comparison->changedFields)->toContain('/facts/sensitive');
    expect(fn (): string|JsonResponse|false => match ($format) {
        'php' => serialize($comparison),
        'json' => json_encode($comparison, JSON_THROW_ON_ERROR),
        'response' => new JsonResponse($comparison),
    })->toThrow(LogicException::class, 'Conflict evidence requires explicit presentation');
})->with(['php', 'json', 'response']);

it('reports repeated reservation expiry without publishing an unreserved job', function (): void {
    Queue::fake();
    sendEvent(browser: true);
    $this->travel(61)->seconds();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update "provider_events" set "recover_at"')) {
            $this->travel(61)->seconds();
        }
    });
    expect(Artisan::call('provider-events:recover'))->toBe(1)
        ->and(Artisan::output())->toContain('changed=0 skipped=0 failed=1');
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
});

it('keeps pruning metrics consistent when a prune runs during reporting', function (): void {
    $this->freezeTime();
    sendEvent(attendance(id: 'eligible'));
    sendEvent();
    sendEvent(attendance([]));
    $this->travel(32)->days();
    $pruned = false;
    DB::listen(static function (QueryExecuted $query) use (&$pruned): void {
        if (! $pruned && str_contains($query->sql, 'payload_expires_at') && str_contains(strtolower($query->sql), 'count(')) {
            $pruned = true;
            Artisan::call('provider-events:prune --execute');
        }
    });
    $report = static fn (): P\PruningStatus => app(P\Diagnostics::class)->status(new P\StatusQuery('classroom'))->pruning['payload'];
    $before = $report();
    expect($pruned)->toBeTrue()
        ->and($before->eligible)->toBe(1)
        ->and($before->oldestOverdueSeconds)->toBe(2 * 86400)
        ->and($before->blocked)->toBe(1);
    $after = $report();
    expect($after->eligible)->toBe(0)
        ->and($after->oldestOverdueSeconds)->toBeNull()
        ->and($after->blocked)->toBe(1);
});
