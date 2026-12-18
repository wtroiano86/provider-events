<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\Classroom;
use Tests\Fixtures\Survey;
use WTroiano\ProviderEvents as P;

beforeEach(function (): void {
    registerClassroom();
    Schema::create('jobs', static function (Blueprint $table): void {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->integer('attempts');
        $table->integer('reserved_at')->nullable();
        $table->integer('available_at');
        $table->integer('created_at');
    });
    config([
        'queue.connections.durable' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'after_commit' => true],
        'queue.connections.inline' => ['driver' => 'sync', 'after_commit' => true],
        'provider-events.queue.connection' => 'durable',
    ]);
});

it('publishes a retry at the first whole second on or after eligibility', function (int $micros, int $seconds, int $latency): void {
    $start = Carbon::createFromTimestamp(1800000000)->setMicrosecond($micros);
    $this->travelTo($start);
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException;
    Event::listen(P\Events\ProviderEventRetryScheduled::class, function () use ($latency): void {
        $this->travel($latency)->seconds();
    });
    sendEvent();
    expect(DB::table('provider_events')->sole()->available_at)->toBe(1800000010000000 + $micros)
        ->and(DB::table('jobs')->sole()->available_at)->toBe(1800000000 + $seconds);
    $this->travelTo($start->copy()->startOfSecond()->addSeconds($seconds - 1));
    expect(Queue::connection('durable')->pop())->toBeNull();
    $this->travel(1)->second();
    app(Classroom::class)->effect = null;
    Queue::connection('durable')->pop()->fire();
    expect(DB::table('provider_events')->sole()->status)->toBe('completed')
        ->and(DB::table('provider_events')->sole()->attempts)->toBe(2);
})->with([[900000, 11, 0], [0, 10, 2], [900000, 11, 2]]);

it('publishes committed work even when an unrelated transaction rolls back', function (string $queue): void {
    config(['database.connections.other' => ['driver' => 'sqlite', 'database' => ':memory:'], 'provider-events.queue.connection' => $queue]);
    $other = DB::connection('other');
    $other->beginTransaction();
    try {
        expect(sendEvent(browser: true)->getStatusCode())->toBe(200)
            ->and($other->transactionLevel())->toBe(1);
    } finally {
        $other->rollBack();
    }
    if ($queue === 'durable') {
        expect(DB::table('jobs')->count())->toBe(1);
        Queue::connection('durable')->pop()->fire();
    }
    expect(DB::table('provider_events')->sole()->status)->toBe('completed')
        ->and(app(Classroom::class)->calls)->toHaveCount(1);
})->with(['durable', 'inline']);

it('treats an identity mismatch on either side of a conflict as unreadable', function (bool $original): void {
    $scope = new P\Scope('org', 'campus');
    foreach (['a', 'b'] as $id) {
        sendEvent(attendance(id: $id), $scope);
        sendEvent(attendance(['session' => 'new'], id: $id), $scope);
    }
    [$a, $b] = DB::table('provider_events')->orderBy('id')->get()->all();
    $conflicts = DB::table('provider_event_receipts')->where('disposition', 'conflict');
    $receipt = (clone $conflicts)->where('provider_event_id', $a->id)->sole();
    if ($original) {
        DB::table('provider_events')->where('id', $a->id)->update(['payload' => $b->payload]);
    } else {
        $other = (clone $conflicts)->where('provider_event_id', $b->id)->sole();
        $conflicts->where('id', $receipt->id)->update(['payload' => $other->payload]);
    }
    app()->instance(P\Contracts\AuthorizesConflictInspection::class, new class implements P\Contracts\AuthorizesConflictInspection
    {
        public function authorize(P\ConflictComparison $input): void {}
    });
    $result = app(P\ConflictInspector::class)->compare(new P\ConflictComparison('classroom', $receipt->id, $scope));
    expect($original ? $result->originalAvailability : $result->incomingAvailability)->toBe(P\EvidenceAvailability::Unreadable)
        ->and($original ? $result->original : $result->incoming)->toBeNull()
        ->and($original ? $result->incoming->eventId : $result->original->eventId)->toBe('a')
        ->and($result->changedFields)->toBeNull();
})->with([true, false]);

it('rejects noncanonical encodings of an otherwise valid cursor', function (string $suffix): void {
    sendEvent();
    sendEvent();
    $id = DB::table('provider_events')->sole()->id;
    $receipts = app(P\Receipts::class);
    $cursor = $receipts->forEvent(new P\ReceiptQuery('classroom', $id, limit: 1))->nextCursor;
    expect($cursor)->not->toBeNull();
    expect(fn () => $receipts->forEvent(new P\ReceiptQuery('classroom', $id, cursor: $cursor.$suffix)))->toThrow(InvalidArgumentException::class);
})->with(['!', "\n"]);

it('does not notify or execute when a conditional claim affects no rows', function (): void {
    Event::fake([P\Events\ProviderEventProcessing::class]);
    DB::statement("CREATE TRIGGER skip_claim BEFORE UPDATE ON provider_events WHEN NEW.status = 'processing' BEGIN SELECT RAISE(IGNORE); END");
    sendEvent();
    expect(DB::table('provider_events')->sole()->attempts)->toBe(0)
        ->and(app(Classroom::class)->calls)->toBeEmpty();
    Event::assertNotDispatched(P\Events\ProviderEventProcessing::class);
});

it('rolls back a decision when the lease expires during the final update', function (string $outcome): void {
    config(['provider-events.processing.lease' => 1]);
    Event::fake([P\Events\ProviderEventCompleted::class, P\Events\ProviderEventHeld::class, P\Events\ProviderEventRetryScheduled::class]);
    app(Classroom::class)->effect = function () use ($outcome): P\Decision {
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_starts_with($sql, 'update "provider_events"') && str_contains($sql, '"lease_token"')) {
                $this->travel(1300)->milliseconds();
            }
        });

        return match ($outcome) {
            'complete' => P\Decision::applied('late'),
            'hold' => P\Decision::held('late'),
            'retry' => throw new RuntimeException,
        };
    };
    expect(sendEvent()->getStatusCode())->toBe(200);
    $row = DB::table('provider_events')->sole();
    expect($row->status)->toBe('processing')->and($row->revision)->toBe(1)
        ->and($row->decision)->toBeNull()->and($row->reference)->toBeNull()
        ->and($row->lease_token)->not->toBeNull()->and(DB::table('jobs')->count())->toBe(0);
    Event::assertNothingDispatched();
})->with(['complete', 'hold', 'retry']);

it('returns the committed immediate outcome even if refreshing the row fails', function (): void {
    app()->singleton(Survey::class);
    app(P\Registry::class)->register(new P\Integration('instant', Survey::class, Classroom::class, P\Mode::Immediate));

    $fail = true;
    Event::listen(P\Events\ProviderEventCompleted::class, static function () use (&$fail): void {
        DB::connection()->beforeExecuting(static function (string $sql) use (&$fail): void {
            if ($fail && str_starts_with($sql, 'select') && str_contains($sql, 'provider_events')) {
                throw new RuntimeException('Read unavailable');
            }
        });
    });
    expect(sendEvent(key: 'instant')->getStatusCode())->toBe(204);
    $fail = false;
    $result = app(Survey::class)->results[0];
    expect(DB::table('provider_events')->sole()->status)->toBe('completed')
        ->and($result->outcome)->toBe(P\Outcome::Accepted)
        ->and($result->status)->toBe(P\Status::Completed)
        ->and($result->decision)->toBe(P\DecisionType::Applied)
        ->and($result->reference)->toBe('attendance-1');
});

it('rejects an occurrence outside the readable UTC format before accepting evidence', function (string $date): void {
    Event::fake();
    Queue::fake();
    $event = new P\ProviderEvent('future', 'checkin', occurredAt: new DateTimeImmutable($date));
    expect(sendEvent(P\Inbound::event($event))->getStatusCode())->toBe(400)
        ->and(DB::table('provider_events')->count())->toBe(0)
        ->and(DB::table('provider_event_receipts')->count())->toBe(0)
        ->and(app(Classroom::class)->calls)->toBeEmpty();
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
})->with(['+10000-01-01T00:00:00Z', '9999-12-31T23:59:59-01:00']);

it('round trips the last microsecond of year 9999 in UTC', function (): void {
    $at = new DateTimeImmutable('9999-12-31T23:59:59.999999Z');
    expect(sendEvent(P\Inbound::event(new P\ProviderEvent('edge', 'checkin', occurredAt: $at)))->getStatusCode())->toBe(200)
        ->and(app(Classroom::class)->calls[0]->event->occurredAt)->toEqual($at);
});

it('keeps acceptance but reports unknown state when no committed processing snapshot is available', function (): void {
    app()->singleton(Survey::class);
    app(P\Registry::class)->register(new P\Integration('async', Survey::class, Classroom::class));
    Queue::fake();
    Event::listen(P\Events\ProviderEventAccepted::class, static function (): void {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'select') && str_contains($sql, 'provider_events')) {
                throw new RuntimeException('Read unavailable');
            }
        });
    });
    expect(sendEvent(key: 'async')->getStatusCode())->toBe(204);
    $result = app(Survey::class)->results[0];
    expect($result->outcome)->toBe(P\Outcome::Accepted)
        ->and($result->receiptId)->not->toBeNull()
        ->and($result->status)->toBeNull()
        ->and($result->decision)->toBeNull();
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
});

it('reports a committed resume when publication fails', function (int $delay, bool $failRenewal): void {
    app(Classroom::class)->effect = static fn (): P\Decision => P\Decision::held('review');
    sendEvent();
    $held = DB::table('provider_events')->sole();
    $request = new P\ResumeEvent('classroom', $held->id, $held->revision);
    config(['provider-events.queue.connection' => 'missing']);
    Log::spy();
    DB::connection()->beforeExecuting(function (string $sql) use ($delay, &$failRenewal): void {
        if (str_starts_with($sql, 'update "provider_events"') && str_contains($sql, '"cycle_attempts"')) {
            $this->travel($delay)->seconds();
        }
        if ($failRenewal && str_starts_with($sql, 'update "provider_events" set "recover_at"')) {
            throw new RuntimeException('Renewal failed');
        }
    });
    $events = app(P\Events::class);
    expect($events->resume($request)->outcome)->toBe(P\MutationOutcome::Changed)
        ->and($events->resume($request)->outcome)->toBe(P\MutationOutcome::Stale)
        ->and(DB::table('provider_events')->sole()->status)->toBe('pending')
        ->and(DB::table('jobs')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->with('Provider Events failure', ['operation' => 'dispatch'])->once();
    $failRenewal = false;
    config(['provider-events.queue.connection' => 'durable']);
    $this->travel(61)->seconds();
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);
})->with([[0, false], [61, false], [61, true]]);

it('publishes once across slow lifecycle listeners and recovery', function (bool $retry, bool $competing): void {
    $this->freezeTime();
    $start = P\Internal\Support\Time::now();
    $observed = null;
    Event::listen($retry ? P\Events\ProviderEventRetryScheduled::class : P\Events\ProviderEventAccepted::class, function () use ($competing, &$observed): void {
        $this->travel(71)->seconds();
        if ($competing) {
            Artisan::call('provider-events:recover');
            $observed = Artisan::output();
        }
    });
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException;
    sendEvent(browser: true);
    if ($retry) {
        Queue::connection('durable')->pop()->fire();
    }
    if ($competing) {
        expect($observed)->toContain('changed=1');
    }
    expect(DB::table('provider_events')->sole()->available_at)->toBe($start + ($retry ? 10000000 : 0))
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('changed=0')
        ->and(DB::table('jobs')->count())->toBe(1);
})->with([false, true])->with([false, true]);

it('refreshes initial holds after listeners with the committed hold as fallback', function (bool $failRead): void {
    app()->singleton(Survey::class);
    app(P\Registry::class)->register(new P\Integration('survey', Survey::class, Classroom::class));
    Event::listen(P\Events\ProviderEventHeld::class, static function (P\Events\ProviderEventHeld $held) use (&$failRead): void {
        app(P\Events::class)->dismiss(new P\DismissEvent($held->integration, $held->eventId, $held->revision, 'retired'));
        DB::connection()->beforeExecuting(static function (string $sql) use (&$failRead): void {
            if ($failRead && str_starts_with($sql, 'select') && str_contains($sql, 'provider_events')) {
                throw new RuntimeException('Read unavailable');
            }
        });
    });
    expect(sendEvent(attendance(version: 2), key: 'survey')->getStatusCode())->toBe(204);
    $first = app(Survey::class)->results[0];
    expect($first->status)->toBe($failRead ? P\Status::Held : P\Status::Dismissed)
        ->and($first->reason)->toBe($failRead ? 'unsupported_version' : null)
        ->and($first->decision)->toBeNull();
    $failRead = false;
    sendEvent(attendance(version: 2), key: 'survey');
    $duplicate = app(Survey::class)->results[1];
    expect($duplicate->outcome)->toBe(P\Outcome::Duplicate)
        ->and($duplicate->status)->toBe(P\Status::Dismissed)
        ->and($duplicate->reason)->toBeNull()
        ->and(app(Classroom::class)->calls)->toBeEmpty();
})->with([false, true]);

it('leaves an overdue synchronous retry immediately recoverable after a slow listener', function (): void {
    $this->freezeTime();
    config(['provider-events.queue.connection' => 'inline']);
    $start = P\Internal\Support\Time::now();
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException;
    Event::listen(P\Events\ProviderEventRetryScheduled::class, function (): void {
        $this->travel(71)->seconds();
    });
    sendEvent();
    $pending = DB::table('provider_events')->sole();
    expect($pending->status)->toBe('pending')
        ->and($pending->attempts)->toBe(1)
        ->and($pending->available_at)->toBe($start + 10000000)
        ->and($pending->recover_at)->toBe($start + 70000000);
    app(Classroom::class)->effect = null;
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('examined=1 changed=1')
        ->and(DB::table('provider_events')->sole()->status)->toBe('completed')
        ->and(app(Classroom::class)->calls)->toHaveCount(2);
});
