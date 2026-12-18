<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\Classroom;
use WTroiano\ProviderEvents as P;

beforeEach(function (): void {
    registerClassroom();
});

it('refuses silent PDO writes before claiming acceptance', function (bool $queued): void {
    Event::fake();
    Queue::fake();
    DB::statement("CREATE TRIGGER fail_receipt BEFORE INSERT ON provider_event_receipts BEGIN SELECT RAISE(ABORT, 'receipt_failed'); END");
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        $first = sendEvent(browser: $queued);
        $second = sendEvent(browser: $queued);
        expect([$first->getStatusCode(), $second->getStatusCode()])->toBe([503, 503])
            ->and($pdo->getAttribute(PDO::ATTR_ERRMODE))->toBe(PDO::ERRMODE_SILENT)
            ->and(DB::table('provider_events')->count())->toBe(0)
            ->and(DB::table('provider_event_receipts')->count())->toBe(0)
            ->and(app(Classroom::class)->calls)->toBeEmpty();
        Queue::assertNothingPushed();
        Event::assertNothingDispatched();
    } finally {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
})->with([true, false]);

it('rolls back zero-row inserts for every disposition', function (string $target): void {
    Queue::fake();
    $existing = in_array($target, ['duplicate', 'conflict'], true);
    if ($existing) {
        sendEvent();
    }
    Event::fake();
    $table = $target === 'event' ? 'provider_events' : 'provider_event_receipts';
    DB::statement("CREATE TRIGGER skip_insert BEFORE INSERT ON $table BEGIN SELECT RAISE(IGNORE); END");
    $response = sendEvent($target === 'conflict' ? attendance([]) : attendance(), browser: true);
    expect($response->getStatusCode())->toBe(503)
        ->and(DB::table('provider_events')->count())->toBe((int) $existing)
        ->and(DB::table('provider_event_receipts')->count())->toBe((int) $existing);
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
})->with(['event', 'original', 'duplicate', 'conflict']);

it('hydrates integer columns from stringified PDO results without changing textual values', function (): void {
    $pdo = DB::connection()->getPdo();
    $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    try {
        $scope = new P\Scope('007', '0');
        $input = attendance(['session' => '003'], id: '0002');
        expect(sendEvent($input, $scope)->getStatusCode())->toBe(200)
            ->and(sendEvent($input, $scope)->getStatusCode())->toBe(200)
            ->and(sendEvent(attendance([], id: '0002'), $scope)->getStatusCode())->toBe(409);
        $raw = DB::table('provider_events')->sole();
        $event = app(P\Events::class)->find(new P\EventLookup('classroom', $raw->id, $scope));
        $page = app(P\Receipts::class)->forEvent(new P\ReceiptQuery('classroom', $raw->id, $scope));
        expect($raw->revision)->toBe('2')->and($event->revision)->toBe(2)
            ->and($event->attempts)->toBe(1)->and($event->status)->toBe(P\Status::Completed)
            ->and($event->completedAt)->toBeInstanceOf(DateTimeImmutable::class)
            ->and($page->items)->toHaveCount(3)->and($page->items[0]->incomingVersion)->toBe(1)
            ->and($page->items[0]->originalVersion)->toBe(1)
            ->and(app(Classroom::class)->calls[0]->scope)->toEqual($scope)
            ->and(app(Classroom::class)->calls[0]->event->facts)->toBe(['session' => '003']);
    } finally {
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
});

it('retains a fresh dispatch reservation after a delayed resume write', function (): void {
    $this->freezeTime();
    Queue::fake();
    app(Classroom::class)->effect = static fn (): P\Decision => P\Decision::held('review');
    sendEvent();
    $held = DB::table('provider_events')->sole();
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update "provider_events"') && str_contains($sql, '"cycle_attempts"')) {
            $this->travel(61)->seconds();
        }
    });
    $result = app(P\Events::class)->resume(new P\ResumeEvent('classroom', $held->id, $held->revision));
    expect($result->outcome)->toBe(P\MutationOutcome::Changed)
        ->and(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(Artisan::output())->toContain('changed=0')
        ->and(DB::table('provider_events')->sole()->recover_at)->toBe(P\Internal\Support\Time::now() + 60000000);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
});

it('orders review times and retention after acknowledgement even across clock skew', function (): void {
    sendEvent();
    sendEvent(attendance([]));
    $receipts = app(P\Receipts::class);
    $id = $receipts->openConflicts(new P\ReviewQuery('classroom'))->items[0]->id;
    $this->travel(10)->seconds();
    expect($receipts->acknowledgeConflict(new P\ReceiptLookup('classroom', $id))->outcome)->toBe(P\MutationOutcome::Changed);
    $this->travelBack();
    expect($receipts->resolveConflict(new P\ResolveConflict('classroom', $id))->outcome)->toBe(P\MutationOutcome::Changed);
    $row = DB::table('provider_event_receipts')->where('id', $id)->sole();
    expect($row->resolved_at)->toBeGreaterThanOrEqual($row->acknowledged_at)
        ->and($row->expires_at)->toBe($row->resolved_at + 30 * 86400000000);
});

it('refuses malformed integer data instead of truncating it during lookup', function (): void {
    sendEvent();
    $id = DB::table('provider_events')->sole()->id;
    DB::table('provider_events')->update(['revision' => '12invalid']);
    expect(fn (): ?P\EventSummary => app(P\Events::class)->find(new P\EventLookup('classroom', $id)))
        ->toThrow(UnexpectedValueException::class, 'Invalid database integer for revision');
});

it('keeps review transitions scoped when acquiring the receipt lock', function (): void {
    sendEvent();
    sendEvent(attendance([]));
    $receipts = app(P\Receipts::class);
    $id = $receipts->openConflicts(new P\ReviewQuery('classroom'))->items[0]->id;
    $wrong = new P\Scope('other');
    expect($receipts->acknowledgeConflict(new P\ReceiptLookup('classroom', $id, $wrong))->outcome)->toBe(P\MutationOutcome::NotFound)
        ->and($receipts->resolveConflict(new P\ResolveConflict('classroom', $id, $wrong))->outcome)->toBe(P\MutationOutcome::NotFound)
        ->and(DB::table('provider_event_receipts')->where('id', $id)->sole()->conflict_status)->toBe('unresolved');
});
