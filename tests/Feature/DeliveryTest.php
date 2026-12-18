<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\Classroom;
use Tests\Fixtures\Survey;
use WTroiano\ProviderEvents\ActivityQuery;
use WTroiano\ProviderEvents as P;
use WTroiano\ProviderEvents\Contracts\AuthorizesConflictInspection;
use WTroiano\ProviderEvents\Decision;
use WTroiano\ProviderEvents\DismissEvent;
use WTroiano\ProviderEvents\EventKeyLookup;
use WTroiano\ProviderEvents\MutationOutcome;
use WTroiano\ProviderEvents\NavigationContext;
use WTroiano\ProviderEvents\ReceiptLookup;
use WTroiano\ProviderEvents\ReceiptQuery;
use WTroiano\ProviderEvents\ResumeEvent;
use WTroiano\ProviderEvents\ReviewQuery;
use WTroiano\ProviderEvents\Scope;

beforeEach(function (): void {
    registerClassroom();
});

it('pins exact identity, canonical UTC evidence and one execution across channels', function (): void {
    $scope = new Scope(account: 'campus-east');
    $response = sendEvent(scope: $scope);
    expect($response->getStatusCode())->toBe(200)->and($response->getContent())->toBe('');
    $row = DB::table('provider_events')->sole();
    expect($row->event_key)->toBe('ae7f471183117ac7fd9bab8b1267131b60571a0ed5565d921d806154a9dd88b8')
        ->and($row->activity_key)->toBe('480a13ed6c27dc5f273abe3da7734a78e5e93d2933bdfc45051c267b5bf6d5ac')
        ->and($row->fingerprint)->toBe('646b56fe8fd2098d4b7aabdb826bfe3689a4882886d8b4f4ec1ebe7777f68eb3')
        ->and($row->status)->toBe('completed')->and(json_encode($row))->not->toContain('checkin-781', 'enrollment-54', 'lesson-7');
    expect(sendEvent(attendance(version: 2), $scope, true)->getStatusCode())->toBe(200)
        ->and(sendEvent(attendance(['session' => '007']), $scope)->getStatusCode())->toBe(409)
        ->and(DB::table('provider_event_receipts')->orderBy('id')->pluck('disposition')->all())->toBe(['original', 'duplicate', 'conflict'])
        ->and(app(Classroom::class)->calls)->toHaveCount(1)
        ->and(app(Classroom::class)->calls[0]->scope)->toEqual($scope);
    $events = app(P\Events::class);
    expect($events->find(new P\EventLookup('classroom', $row->id)))->toBeNull()
        ->and($events->byKey(new EventKeyLookup('classroom', $row->event_key, $scope))->decision)->toBe(P\DecisionType::Applied);
});

it('protects open conflicts, compares authorized snapshots and prunes terminal history', function (): void {
    sendEvent();
    sendEvent(attendance(['a~/b' => ['z' => null]], 2));
    $receipts = app(P\Receipts::class);
    $conflict = $receipts->openConflicts(new ReviewQuery('classroom'))->items[0];
    $input = new P\ConflictComparison('classroom', $conflict->id);
    $inspector = app(P\ConflictInspector::class);
    expect(fn () => $inspector->compare($input))->toThrow(AuthorizationException::class);
    app()->instance(AuthorizesConflictInspection::class, new class implements AuthorizesConflictInspection
    {
        public function authorize(P\ConflictComparison $input): void {}
    });
    expect($inspector->compare($input)->changedFields)->toBe(['/facts/a~0~1b', '/facts/session'])
        ->and($receipts->acknowledgeConflict(new ReceiptLookup('classroom', $conflict->id))->outcome)->toBe(MutationOutcome::Changed);
    $this->travel(400)->days();
    expect(Artisan::call('provider-events:prune --execute'))->toBe(0)
        ->and(DB::table('provider_events')->value('payload'))->not->toBeNull()
        ->and(app(P\Diagnostics::class)->status(new P\StatusQuery('classroom'))->pruning['payload']->blocked)->toBe(1);
    $resolve = new P\ResolveConflict('classroom', $conflict->id, reason: 'reviewed');
    expect($receipts->resolveConflict($resolve)->outcome)->toBe(MutationOutcome::Changed)
        ->and($receipts->resolveConflict($resolve)->outcome)->toBe(MutationOutcome::Ineligible);
    Artisan::call('provider-events:prune');
    expect($inspector->compare($input)->incomingVersion)->toBe(2)->and($inspector->compare($input)->originalAvailability)->toBe(P\EvidenceAvailability::Available);
    Artisan::call('provider-events:prune --execute');
    expect($inspector->compare($input)->originalAvailability)->toBe(P\EvidenceAvailability::Expired);
    $this->travel(31)->days();
    Artisan::call('provider-events:prune --execute');
    Artisan::call('provider-events:prune --execute');
    expect(DB::table('provider_events')->count())->toBe(0);
});

it('recovers lost dispatch and schedules bounded attempts without creating receipts', function (): void {
    Queue::fake();
    sendEvent(browser: true);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 1);
    expect(DB::table('provider_events')->value('status'))->toBe('pending');
    config(['provider-events.processing.max_attempts' => 2]);
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException('private');
    $this->travel(61)->seconds();
    expect(Artisan::call('provider-events:recover'))->toBe(0);
    Queue::assertPushed(P\Internal\ProcessEvent::class, 2);
    $job = Queue::pushed(P\Internal\ProcessEvent::class)->first();
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    expect(DB::table('provider_events')->value('attempts'))->toBe(1);
    $this->travel(11)->seconds();
    app()->call([$job, 'handle']);
    $events = app(P\Events::class);
    $held = $events->held(new ReviewQuery('classroom'))->items[0];
    expect($held->reason)->toBe('attempts_exhausted');
    app(Classroom::class)->effect = null;
    expect($events->resume(new ResumeEvent('classroom', $held->id, $held->revision))->outcome)->toBe(MutationOutcome::Changed)
        ->and($events->dismiss(new DismissEvent('classroom', $held->id, $held->revision, 'obsolete'))->outcome)->toBe(MutationOutcome::Stale);
    app()->call([$job, 'handle']);
    expect(DB::table('provider_events')->value('attempts'))->toBe(3)->and(DB::table('provider_event_receipts')->count())->toBe(1);
});

it('rejects unsafe facts before storage', function (array $facts): void {
    expect(sendEvent(attendance($facts))->getStatusCode())->toBe(400)
        ->and(DB::table('provider_events')->count())->toBe(0);
})->with([[['x' => 1.2]], [['key' => "\xff"]], [['mixed' => [1, 'b' => true]]], [['large' => str_repeat('a', 65536)]], [['bad' => new stdClass]], [['list']]]);

it('sorts nested maps while preserving list order, nulls and leading zeros', function (): void {
    sendEvent(attendance(['map' => ['z' => null, 'a' => '01'], 'list' => [1, true]]));
    expect(sendEvent(attendance(['list' => [1, true], 'map' => ['a' => '01', 'z' => null]], 2))->getStatusCode())->toBe(200);
    foreach ([['list' => [true, 1], 'map' => ['a' => '01', 'z' => null]], ['list' => [1, true], 'map' => ['a' => '01']], ['list' => [1, true], 'map' => ['a' => '1', 'z' => null]]] as $facts) {
        expect(sendEvent(attendance($facts))->getStatusCode())->toBe(409);
    }
    expect(app(Classroom::class)->calls)->toHaveCount(1);
});

it('refuses all receipt paths within caller transactions and rolls back failed receipt writes', function (): void {
    sendEvent();
    Event::fake();
    Queue::fake();
    DB::beginTransaction();
    DB::statement('create table caller (id integer)');
    DB::table('caller')->insert(['id' => 1]);
    foreach ([attendance(), attendance([]), attendance(id: 'new')] as $input) {
        expect(sendEvent($input)->getStatusCode())->toBe(503);
    }
    expect(DB::transactionLevel())->toBe(1)->and(DB::table('caller')->count())->toBe(1);
    DB::rollBack();
    DB::statement("CREATE TRIGGER fail_receipt BEFORE INSERT ON provider_event_receipts BEGIN SELECT RAISE(ABORT, 'receipt_failed'); END");
    expect(sendEvent(attendance(id: 'other'))->getStatusCode())->toBe(503)
        ->and(DB::table('provider_events')->count())->toBe(1)->and(DB::table('provider_event_receipts')->count())->toBe(1)->and(app(Classroom::class)->calls)->toHaveCount(1);
    Event::assertNothingDispatched();
    Queue::assertNothingPushed();
});

it('binds keyset cursors to the exact scope and filter', function (): void {
    $this->freezeTime();
    $scope = new Scope('A');
    foreach (['one', 'two', 'three'] as $id) {
        sendEvent(attendance(id: $id), $scope);
    }
    sendEvent(attendance(id: 'one'), new Scope('a'));
    $events = app(P\Events::class);
    $page = $events->forActivity(new ActivityQuery('classroom', 'enrollment-54', $scope, 2));
    expect($page->items)->toHaveCount(2)->and($page->nextCursor)->not->toBeNull();
    $last = $events->forActivity(new ActivityQuery('classroom', 'enrollment-54', $scope, 2, $page->nextCursor));
    expect($last->items)->toHaveCount(1)->and($last->nextCursor)->toBeNull()
        ->and($last->items[0]->id)->toBe(DB::table('provider_events')->orderBy('id')->value('id'));
    expect(fn () => $events->held(new ReviewQuery('classroom', $scope, cursor: $page->nextCursor)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $events->forActivity(new ActivityQuery('classroom', 'enrollment-54', new Scope('a'), cursor: $page->nextCursor)))->toThrow(InvalidArgumentException::class);
});

it('dismisses incompatible holds and preserves duplicate protection', function (): void {
    sendEvent(attendance(version: 2));
    $events = app(P\Events::class);
    $held = $events->held(new ReviewQuery('classroom'))->items[0];
    expect($held->reason)->toBe('unsupported_version')
        ->and($events->resume(new ResumeEvent('classroom', $held->id, 0))->outcome)->toBe(MutationOutcome::Ineligible)
        ->and($events->dismiss(new DismissEvent('classroom', $held->id, 0, 'retired', new Scope('other')))->outcome)->toBe(MutationOutcome::NotFound)
        ->and($events->dismiss(new DismissEvent('classroom', $held->id, 0, 'retired'))->outcome)->toBe(MutationOutcome::Changed)
        ->and(sendEvent()->getStatusCode())->toBe(200);
    $row = $events->find(new P\EventLookup('classroom', $held->id));
    expect($row->status)->toBe(P\Status::Dismissed)->and($row->reason)->toBe('unsupported_version')->and($row->dismissalReason)->toBe('retired')->and($row->decision)->toBeNull()->and($row->completedAt)->toBeNull()
        ->and(app(Classroom::class)->calls)->toBeEmpty();
});

it('ignores stale completion and recovers expiry only once', function (bool $queued): void {
    app(Classroom::class)->effect = function (): Decision {
        $this->travel(121)->seconds();

        return Decision::applied('late');
    };
    sendEvent(browser: $queued);
    expect(DB::table('provider_events')->value('status'))->toBe('processing');
    expect(Artisan::call('provider-events:recover'))->toBe(0);
    Artisan::call('provider-events:recover');
    $row = DB::table('provider_events')->sole();
    expect($row->status)->toBe('pending')->and($row->reason)->toBe('lease_expired')->and($row->reference)->toBeNull()->and($row->attempts)->toBe(1);
    app(Classroom::class)->effect = null;
    $this->travel(71)->seconds();
    Artisan::call('provider-events:recover');
    expect(DB::table('provider_events')->value('reference'))->toBe('attendance-1');
})->with([true, false]);

it('keeps navigation local to each verified return and fails closed', function (): void {
    app()->singleton(Survey::class);
    app(P\Registry::class)->register(new P\Integration('survey', Survey::class, Classroom::class));
    Queue::fake();
    Event::fake();
    foreach (['completed' => 'thanks', 'disqualified' => 'ineligible', 'terminated' => 'ended'] as $key => $path) {
        $response = sendEvent(P\Inbound::navigation(new NavigationContext('survey.'.$key)), browser: true, key: 'survey');
        expect($response->getStatusCode())->toBe(302)->and($response->headers->get('Location'))->toBe(url('/'.$path));
    }
    foreach ([P\Inbound::navigation(), P\Inbound::navigation(new NavigationContext('unknown'))] as $navigation) {
        expect(sendEvent($navigation, browser: true, key: 'survey')->getStatusCode())->toBe(204);
    }
    expect(sendEvent(browser: true, key: 'survey')->getStatusCode())->toBe(403)
        ->and(sendEvent(P\Inbound::forbidden('binding'), browser: true, key: 'survey')->getStatusCode())->toBe(403)
        ->and(sendEvent(P\Inbound::navigation())->getStatusCode())->toBe(403)
        ->and(sendEvent(P\Inbound::navigation(), browser: true)->getStatusCode())->toBe(204)
        ->and(sendEvent(key: 'unknown')->getStatusCode())->toBe(404)
        ->and(DB::table('provider_events')->count())->toBe(0);
    expect(DB::table('provider_event_receipts')->count())->toBe(0);
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
});

it('isolates responder and listener failures from application decisions', function (): void {
    app()->singleton(Survey::class);
    app(P\Registry::class)->register(new P\Integration('survey', Survey::class, Classroom::class));
    app(Survey::class)->fail = true;
    Event::listen(P\Events\ProviderEventAccepted::class, static fn (): never => throw new RuntimeException);
    app(Classroom::class)->effect = static fn (): Decision => Decision::rejected('policy');
    expect(sendEvent(key: 'survey')->getStatusCode())->toBe(500);
    app(Survey::class)->fail = false;
    sendEvent(key: 'survey');
    sendEvent(attendance([]), key: 'survey');
    [, $duplicate,$conflict] = app(Survey::class)->results;
    expect($duplicate->outcome)->toBe(P\Outcome::Duplicate)->and($duplicate->decision)->toBe(P\DecisionType::Rejected)->and($conflict->eventId)->toBeNull()->and($conflict->status)->toBeNull()->and($conflict->reference)->toBeNull()->and(app(Classroom::class)->calls)->toHaveCount(1);
});

it('validates typed input before lookup or registration', function (): void {
    $id = (string) Str::ulid();
    foreach ([
        fn (): ReviewQuery => new ReviewQuery('x', limit: 0), fn (): ReceiptQuery => new ReceiptQuery('x', $id, limit: 101),
        fn (): ActivityQuery => new ActivityQuery('x', 'y', limit: -1), fn (): ReceiptLookup => new ReceiptLookup('x', 'invalid'),
        fn (): Scope => new Scope(' '), fn (): EventKeyLookup => new EventKeyLookup('x', 'ABC'), fn (): DismissEvent => new DismissEvent('x', $id, -1, 'bad'),
        fn (): ResumeEvent => new ResumeEvent('x', $id, -1), fn (): NavigationContext => new NavigationContext('https://bad.example'),
        fn (): Decision => Decision::held('private note'), fn (): ActivityQuery => new ActivityQuery('x', str_repeat('x', 256)),
        fn () => app(P\Registry::class)->register(new P\Integration('classroom', Classroom::class, Classroom::class)),
        fn () => app(P\Registry::class)->register(new P\Integration('bad', Classroom::class, Classroom::class, supportedVersions: [1, 1])),
        fn () => app(P\Registry::class)->register(new P\Integration('bad', Classroom::class, Classroom::class, supportedVersions: [])),
        fn () => app(P\Events::class)->held(new ReviewQuery('x', cursor: str_repeat('x', 2049))),
    ] as $invalid) {
        expect($invalid)->toThrow(InvalidArgumentException::class);
    }
    expect(sendEvent(P\Inbound::rejected('invalid_payload'))->getStatusCode())->toBe(400);
    expect(sendEvent(attendance(version: 0))->getStatusCode())->toBe(400);
    config(['provider-events.limits.facts_depth' => 1]);
    expect(sendEvent(attendance(['x' => []]))->getStatusCode())->toBe(400);
});

it('rejects invalid configuration at boot', function (string $key, mixed $value): void {
    config(['provider-events.'.$key => $value]);
    expect(fn () => new P\ProviderEventsServiceProvider(app())->boot())->toThrow(InvalidArgumentException::class);
})->with([['queue', 'invalid'], ['queue.name', ' '], ['processing.max_attempts', 0], ['retention.identity_days', 2], ['processing.backoff', []], ['operations.batch_size', 1001]]);

it('lists scoped receipts without evidence and compares independent encrypted sides', function (): void {
    sendEvent();
    sendEvent(P\Inbound::event(new P\ProviderEvent('checkin-781', 'other', 'changed', facts: ['session' => 'lesson-7'])));
    $receipts = app(P\Receipts::class);
    $conflict = $receipts->openConflicts(new ReviewQuery('classroom'))->items[0];
    $page = $receipts->forEvent(new ReceiptQuery('classroom', $conflict->eventId, limit: 1));
    expect($page->items[0])->toEqual($receipts->find(new ReceiptLookup('classroom', $conflict->id)))
        ->and($receipts->forEvent(new ReceiptQuery('classroom', $conflict->eventId, cursor: $page->nextCursor))->items[0]->disposition)->toBe(P\Disposition::Original)
        ->and(json_encode($page))->not->toContain('lesson-7', 'attendance-1');
    app()->instance(AuthorizesConflictInspection::class, new class implements AuthorizesConflictInspection
    {
        public function authorize(P\ConflictComparison $input): void {}
    });
    $inspector = app(P\ConflictInspector::class);
    $query = new P\ConflictComparison('classroom', $conflict->id);
    expect($inspector->compare(new P\ConflictComparison('classroom', $conflict->id, new Scope('a'))))->toBeNull()
        ->and($inspector->compare($query)->changedFields)->toBe(['/activityId', '/kind', '/occurredAt']);
    DB::table('provider_event_receipts')->where('id', $conflict->id)->update(['payload' => 'damaged']);
    expect($inspector->compare($query)->incomingAvailability)->toBe(P\EvidenceAvailability::Unreadable)
        ->and($inspector->compare($query)->original->eventId)->toBe('checkin-781');
    $receipts->resolveConflict(new P\ResolveConflict('classroom', $conflict->id, reviewerReference: 'actor'));
    expect($inspector->compare($query)->changedFields)->toBeNull();
});

it('emits one safe lifecycle notification per transition even after a host write and failure', function (): void {
    $log = [];
    Event::listen('WTroiano\ProviderEvents\Events\*', static function (string $name, array $args) use (&$log): void {
        expect(DB::transactionLevel())->toBe(0);
        $log[] = $args[0];
    });
    DB::statement('create table effects (event_key text unique)');
    app(Classroom::class)->effect = static function (P\Delivery $d): Decision {
        DB::table('effects')->insertOrIgnore(['event_key' => $d->eventKey]);
        if ($d->attempt === 1) {
            throw new RuntimeException('private failure');
        }

        return Decision::held('investigate');
    };
    sendEvent();
    sendEvent();
    $this->travel(71)->seconds();
    Artisan::call('provider-events:recover');
    sendEvent(attendance([]));
    $events = app(P\Events::class);
    $held = $events->held(new ReviewQuery('classroom'))->items[0];
    app(Classroom::class)->effect = static fn (): Decision => Decision::ignored('obsolete');
    $events->resume(new ResumeEvent('classroom', $held->id, $held->revision));
    expect(array_map(class_basename(...), $log))->toBe(['ProviderEventAccepted', 'ProviderEventProcessing', 'ProviderEventRetryScheduled', 'ProviderEventProcessing', 'ProviderEventHeld', 'ProviderEventConflictDetected', 'ProviderEventProcessing', 'ProviderEventCompleted'])
        ->and(json_encode($log))->not->toContain('private failure', 'lesson-7', 'checkin-781', 'eventKey', 'lease_token')
        ->and(DB::table('effects')->count())->toBe(1)
        ->and($events->dismiss(new DismissEvent('classroom', $held->id, 7, 'obsolete'))->outcome)->toBe(MutationOutcome::Ineligible);
});

it('retains a readable event through key rotation and holds missing keys', function (): void {
    Queue::fake();
    sendEvent(browser: true);
    sendEvent(attendance(id: 'two'), browser: true);
    $jobs = Queue::pushed(P\Internal\ProcessEvent::class);
    $rotated = new Encrypter(str_repeat('b', 32), 'AES-256-CBC');
    $rotated->previousKeys([str_repeat('k', 32)]);
    Crypt::swap($rotated);
    app()->call([$jobs[0], 'handle']);
    $rotated->previousKeys([]);
    app()->call([$jobs[1], 'handle']);
    expect(DB::table('provider_events')->where('id', $jobs[0]->id)->value('status'))->toBe('completed')
        ->and(DB::table('provider_events')->where('id', $jobs[1]->id)->value('reason'))->toBe('unreadable_evidence');
});

it('reports operational failures and keeps failed dispatch recoverable', function (): void {
    config(['provider-events.queue.connection' => 'missing']);
    expect(sendEvent(browser: true)->getStatusCode())->toBe(200);
    $this->travel(61)->seconds();
    expect(Artisan::call('provider-events:recover'))->toBe(1)->and(Artisan::output())->toContain('failed=1');
    expect(Artisan::call('provider-events:recover'))->toBe(0)->and(Artisan::output())->toContain('examined=0');
    expect(Artisan::call('provider-events:prune --limit=0'))->toBe(2)
        ->and(Artisan::call('provider-events:status'))->toBe(0)->and(Artisan::output())->toContain('"pending": 1')
        ->and(Artisan::call('provider-events:prune --limit=1'))->toBe(0);
    DB::statement('drop table provider_event_receipts');
    expect(Artisan::call('provider-events:status'))->toBe(1)->and(Artisan::call('provider-events:prune'))->toBe(1);
});

it('holds corrupt, mismatched and unknown evidence without executing it', function (string $damage): void {
    Queue::fake();
    sendEvent(browser: true);
    $row = DB::table('provider_events')->sole();
    $json = '["checkin-781","kind",null,null,1,[1]]';
    $values = match ($damage) {
        'format' => ['storage_version' => 99],
        'version' => ['version' => 2],
        'structure' => ['payload' => encrypt('[]', false)],
        'fingerprint' => ['fingerprint' => str_repeat('a', 64)],
        'facts' => ['payload' => encrypt($json, false), 'fingerprint' => hash('sha256', '["provider-events",1,"evidence","kind",null,null,[1]]')],
    };
    DB::table('provider_events')->update($values);
    app()->call([Queue::pushed(P\Internal\ProcessEvent::class)->first(), 'handle']);
    expect(DB::table('provider_events')->value('status'))->toBe('held')
        ->and(DB::table('provider_events')->value('reason'))->toBe($damage === 'version' ? 'unsupported_version' : 'unreadable_evidence')
        ->and(app(Classroom::class)->calls)->toBeEmpty();
})->with(['format', 'version', 'structure', 'fingerprint', 'facts']);

it('bounds escaped JSON and refuses unsupported incoming formats', function (): void {
    expect(sendEvent(attendance(['large' => str_repeat("\n", 34000)]))->getStatusCode())->toBe(400);
    sendEvent();
    DB::table('provider_events')->update(['storage_version' => 99]);
    expect(sendEvent()->getStatusCode())->toBe(503)->and(DB::table('provider_event_receipts')->count())->toBe(1);
});

it('rechecks integration availability and budget at claim time', function (string $change): void {
    Queue::fake();
    sendEvent(browser: true);
    match ($change) {
        'retired' => app()->instance(P\Registry::class, new P\Registry),
        'broken' => app()->bind(Classroom::class, static fn (): never => throw new RuntimeException),
        'invalid' => app()->instance(Classroom::class, new stdClass),
        'budget' => DB::table('provider_events')->update(['attempts' => 5, 'cycle_attempts' => 5]),
    };
    app()->call([Queue::pushed(P\Internal\ProcessEvent::class)->first(), 'handle']);
    $row = DB::table('provider_events')->sole();
    expect($row->status)->toBe('held')->and($row->reason)->toBe(match ($change) {
        'budget' => 'attempts_exhausted','invalid' => 'adapter_unavailable',default => 'integration_unavailable'
    })
        ->and($row->decision)->toBeNull();
})->with(['retired', 'broken', 'invalid', 'budget']);

it('does not start an expired claim and reports failed recovery dispatch', function (): void {
    Event::listen(P\Events\ProviderEventProcessing::class, function (): void {
        $this->travel(121)->seconds();
    });
    sendEvent();
    expect(app(Classroom::class)->calls)->toBeEmpty();
    config(['provider-events.queue.connection' => 'missing']);
    expect(Artisan::call('provider-events:recover'))->toBe(1)->and(DB::table('provider_events')->value('reason'))->toBe('lease_expired');
});

it('rejects a container misbinding and unrelated unique errors', function (): void {
    DB::statement('create unique index one_kind on provider_events(kind)');
    sendEvent();
    expect(sendEvent(attendance(id: 'other'))->getStatusCode())->toBe(503)->and(DB::table('provider_event_receipts')->count())->toBe(1);
    app()->instance(Classroom::class, new stdClass);
    expect(app(P\Receiver::class)->callback(new P\ReceiveRequest(Request::create('/'), 'classroom'))->getStatusCode())->toBe(503);
});

it('preserves acceptance when the post-commit status read and error logger fail', function (): void {
    Queue::fake();
    Event::listen(P\Events\ProviderEventAccepted::class, static function (): void {
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_starts_with($sql, 'select * from "provider_events"')) {
                throw new RuntimeException('read failure');
            }
        });
    });
    $logger = app('log');
    app()->instance('log', new class
    {
        public function warning(): never
        {
            throw new RuntimeException;
        }
    });
    try {
        expect(sendEvent(browser: true)->getStatusCode())->toBe(200);
    } finally {
        app()->instance('log', $logger);
    }
    expect(DB::table('provider_event_receipts')->count())->toBe(1);
});

it('splits a shared prune budget and skips rows removed by another pruner', function (): void {
    foreach (range(1, 6) as $id) {
        sendEvent(attendance(id: (string) $id));
    }
    $this->travel(400)->days();
    expect(Artisan::call('provider-events:prune --execute --limit=4'))->toBe(0);
    expect(DB::table('provider_events')->whereNull('payload')->count())->toBe(2)
        ->and(DB::table('provider_event_receipts')->count())->toBe(4);
    expect(Artisan::call('provider-events:prune --execute --limit=3'))->toBe(0);
    expect(DB::table('provider_events')->count())->toBe(5)->and(DB::table('provider_event_receipts')->count())->toBe(3);
    $pruner = app(P\Internal\Operations\Retention::class);
    $now = P\Internal\Support\Time::now();
    $id = $pruner->batch(3, $now)['identity'][0];
    expect($pruner->prune('identity', $id, $now))->toBeTrue()->and($pruner->prune('identity', $id, $now))->toBeFalse();
});

it('skips recovery candidates already reserved or removed', function (): void {
    Queue::fake();
    sendEvent(browser: true);
    $processor = app(P\Internal\Processing\Processor::class);
    $id = DB::table('provider_events')->value('id');
    $this->travel(61)->seconds();
    expect($processor->recover($id))->toBeTrue()->and($processor->recover($id))->toBeFalse()
        ->and($processor->recover((string) Str::ulid()))->toBeFalse();
    Queue::assertPushed(P\Internal\ProcessEvent::class, 2);
});

it('retries an identity disappearing between unique arbitration and the locked read', function (int $collisions, int $status): void {
    sendEvent();
    $prior = (array) DB::table('provider_events')->sole();
    $this->travel(400)->days();
    Artisan::call('provider-events:prune --execute');
    Artisan::call('provider-events:prune --execute');
    expect(DB::table('provider_events')->count())->toBe(0);
    // Inject a competing key that vanishes at rollback, before the retry can lock it.
    $injected = 0;
    DB::connection()->beforeExecuting(static function (string $sql) use ($prior, $collisions, &$injected): void {
        static $inside = false;
        if (! $inside && $injected < $collisions && str_starts_with($sql, 'insert into "provider_events"')) {
            $inside = true;
            $injected++;
            DB::table('provider_events')->insert($prior);
            $inside = false;
        }
    });
    expect(sendEvent()->getStatusCode())->toBe($status)->and($injected)->toBe($collisions)
        ->and(DB::table('provider_event_receipts')->count())->toBe($status === 200 ? 1 : 0);
})->with([[1, 200], [4, 503]]);

it('cannot resume after a concurrent dismissal wins the conditional write', function (): void {
    app(Classroom::class)->effect = static fn (): Decision => Decision::held('review');
    sendEvent();
    $events = app(P\Events::class);
    $held = $events->held(new ReviewQuery('classroom'))->items[0];
    $winner = null;
    // Compete after the initial eligibility read, before resume takes its write lock.
    DB::listen(static function (QueryExecuted $query) use ($events, $held, &$winner): void {
        static $competed = false;
        if (! $competed && str_starts_with($query->sql, 'select * from "provider_events"')) {
            $competed = true;
            $winner = $events->dismiss(new DismissEvent('classroom', $held->id, $held->revision, 'closed'))->outcome;
        }
    });
    expect($events->resume(new ResumeEvent('classroom', $held->id, $held->revision))->outcome)->toBe(MutationOutcome::Stale)
        ->and($winner)->toBe(MutationOutcome::Changed)->and(DB::table('provider_events')->value('status'))->toBe('dismissed');
});

it('skips a claim already reclaimed before handler resolution', function (): void {
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_starts_with($sql, 'select * from "provider_events" where "lease_token"')) {
            DB::table('provider_events')->update(['lease_token' => str_repeat('a', 32)]);
        }
    });
    sendEvent();
    expect(app(Classroom::class)->calls)->toBeEmpty()->and(DB::table('provider_events')->value('lease_token'))->toBe(str_repeat('a', 32));
});

it('rechecks the lease after waiting for write access', function (): void {
    Event::fake([P\Events\ProviderEventCompleted::class]);
    app(Classroom::class)->effect = function (): Decision {
        $waiting = true;
        DB::connection()->beforeExecuting(function () use (&$waiting): void {
            if ($waiting) {
                $waiting = false;
                $this->travel(121)->seconds();
            }
        });

        return Decision::applied('too_late');
    };

    expect(sendEvent()->getStatusCode())->toBe(200);
    $row = DB::table('provider_events')->sole();
    expect($row->status)->toBe('processing')->and($row->reference)->toBeNull();
    Event::assertNotDispatched(P\Events\ProviderEventCompleted::class);
    expect(Artisan::call('provider-events:recover'))->toBe(0)
        ->and(DB::table('provider_events')->value('reason'))->toBe('lease_expired');
});

it('counts exhausted claims separately from a matching application hold code', function (): void {
    config(['provider-events.processing.max_attempts' => 1]);
    app(Classroom::class)->effect = static fn (): Decision => Decision::held('attempts_exhausted');
    sendEvent();
    app(Classroom::class)->effect = static fn (): never => throw new RuntimeException;
    sendEvent(attendance(id: 'failed'));
    sendEvent(attendance(id: 'other'), new Scope('other'));

    $report = app(P\Diagnostics::class)->status(new P\StatusQuery('classroom'));
    expect($report->holdReasons['attempts_exhausted'])->toBe(2)
        ->and($report->exhaustedHolds)->toBe(1);
    expect(Artisan::call('provider-events:status'))->toBe(0)
        ->and(json_decode(Artisan::output(), true)['exhaustedHolds'])->toBe(2);
});

it('round trips the configured facts depth including the storage envelope', function (int $depth): void {
    config(['provider-events.limits.facts_depth' => 512]);
    $facts = ['leaf' => '007'];
    for ($i = 1; $i < $depth; $i++) {
        $facts = ['child' => $facts];
    }
    Queue::fake();
    expect(sendEvent(attendance($facts), browser: true)->getStatusCode())->toBe(200);
    expect(sendEvent(attendance($facts))->getStatusCode())->toBe(200);
    if ($depth === 512) {
        expect(sendEvent(attendance(['nested' => $facts]))->getStatusCode())->toBe(400);
    }
    config(['provider-events.limits.facts_depth' => 16]);
    app()->call([Queue::pushed(P\Internal\ProcessEvent::class)->sole(), 'handle']);
    $decoded = app(Classroom::class)->calls[0]->event->facts;
    for ($i = 1; $i < $depth; $i++) {
        $decoded = $decoded['child'];
    }
    expect($decoded)->toBe(['leaf' => '007'])
        ->and(DB::table('provider_events')->sole()->status)->toBe('completed')
        ->and(DB::table('provider_event_receipts')->where('disposition', 'duplicate')->count())->toBe(1);
})->with([511, 512]);

it('rejects a list whose minimum encoded size exceeds the remaining payload budget', function (): void {
    config(['provider-events.limits.payload_bytes' => 256]);
    expect(sendEvent(attendance(['items' => array_fill(0, 128, 0)]))->getStatusCode())->toBe(400)
        ->and(DB::table('provider_events')->count())->toBe(0);
});
