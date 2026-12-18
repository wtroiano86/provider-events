<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Fixtures\VersionedSurvey;
use WTroiano\ProviderEvents as P;

function installSurvey(int $version): void
{
    app()->instance(VersionedSurvey::class, new VersionedSurvey($version));
    $registry = new P\Registry;
    app()->instance(P\Registry::class, $registry);
    $registry->register(new P\Integration('survey', VersionedSurvey::class, VersionedSurvey::class, browserReturn: P\Mode::Immediate, supportedVersions: [1, 2]));
}

function signedSurvey(string $body): P\ReceiveRequest
{
    $request = Request::create('/return', 'POST', content: $body);
    $request->headers->set('Signature', hash_hmac('sha256', $body, 'fixture'));
    $request->attributes->set('bound', ['A', '01']);

    return new P\ReceiveRequest($request, 'survey', new P\Scope(account: 'A'));
}

it('keeps historical signed shape across deployments, channels and expired payloads', function (int $first, bool $extended): void {
    $old = '{"id":"0001","activity":"01","schema":"original", "session":"7"}';
    $new = '{"id":"0001","activity":"01","schema":"extended","session":"7","course":"08"}';
    $request = signedSurvey($extended ? $new : $old);
    installSurvey($first);
    expect(app(P\Receiver::class)->callback($request)->getStatusCode())->toBe(200);
    $this->travel(31)->days();
    $this->artisan('provider-events:prune --execute')->assertSuccessful();
    expect(DB::table('provider_events')->value('payload'))->toBeNull();
    installSurvey(3 - $first);
    expect(app(P\Receiver::class)->browserReturn($request)->getStatusCode())->toBe(200)
        ->and(app(P\Receiver::class)->browserReturn(signedSurvey($extended ? $old : $new))->getStatusCode())->toBe(409)
        ->and(DB::table('provider_events')->sole()->version)->toBe($first)
        ->and(DB::table('provider_event_receipts')->orderBy('id')->pluck('disposition')->all())->toBe(['duplicate', 'conflict']);
})->with([[1, false], [2, true]]);

it('requires signed original bytes and trusted activity binding before queuing only the ID', function (): void {
    installSurvey(1);
    Queue::fake();
    Event::fake([P\Events\ProviderEventAccepted::class]);
    $input = signedSurvey('{"id":"private-id","activity":"01","schema":"original", "session":"7"}');
    $input->request->attributes->set('bound', ['A', '02']);

    $receiver = app(P\Receiver::class);
    expect($receiver->browserReturn($input)->getStatusCode())->toBe(403);
    $signature = $input->request->header('Signature');
    $input->request->headers->set('Signature', 'invalid');
    expect($receiver->callback($input)->getStatusCode())->toBe(403);
    Queue::assertNothingPushed();
    Event::assertNothingDispatched();
    expect(DB::table('provider_events')->count())->toBe(0);
    $input->request->headers->set('Signature', $signature);
    expect($receiver->callback($input)->getStatusCode())->toBe(200);
    $id = DB::table('provider_events')->sole()->id;
    // The virtual queue policy must not change the v1 ID-only wire format.
    $class = P\Internal\ProcessEvent::class;
    $serialized = sprintf('O:%d:"%s":1:{s:2:"id";s:26:"%s";}', strlen($class), $class, $id);
    Queue::assertPushed($class, static fn (P\Internal\ProcessEvent $job): bool => serialize($job) === $serialized);
    Event::assertDispatchedTimes(P\Events\ProviderEventAccepted::class, 1);
});

it('denies inspection before evidence reads when authorization or audit fails', function (string $failure): void {
    $query = new P\ConflictComparison('survey', (string) Str::ulid());
    if ($failure !== 'missing') {
        app()->instance(P\Contracts\AuthorizesConflictInspection::class, new readonly class($failure) implements P\Contracts\AuthorizesConflictInspection
        {
            public function __construct(private string $failure) {}

            public function authorize(P\ConflictComparison $input): void
            {
                throw $this->failure === 'denied' ? new AuthorizationException : new RuntimeException('Audit unavailable');
            }
        });
    }
    DB::enableQueryLog();
    expect(fn () => app(P\ConflictInspector::class)->compare($query))->toThrow($failure === 'audit' ? RuntimeException::class : AuthorizationException::class);
    expect(DB::getQueryLog())->toBeEmpty();
})->with(['missing', 'denied', 'audit']);

it('refuses a SQLite schema without foreign key protection', function (): void {
    DB::statement('PRAGMA foreign_keys = OFF');
    $migration = require __DIR__.'/../../database/migrations/2026_12_01_000000_create_provider_events_tables.php';
    expect(fn () => $migration->up())->toThrow(LogicException::class, 'Enable SQLite foreign keys');
});
