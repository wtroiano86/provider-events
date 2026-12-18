# Testing a provider integration

[Quick start](../README.md) · [Public API](api.md) · [Troubleshooting](troubleshooting.md)

## Exercise a delivery

Use a disposable database with package and application migrations applied. Run the example after registering the [classroom integration](../examples/ClassroomServiceProvider.php) and installing the [attendance migration](../examples/create_attendance.php). Use a migrated test database without an enclosing transaction. Laravel's `RefreshDatabase` can open a transaction on the package connection. Use a separate test class with `DatabaseMigrations` or an equivalent isolated setup instead.

The following example runs in a bootstrapped Laravel test application with empty tables. It calls the public receiver and uses a synchronous queue so the handler runs before assertions. The secret is a disposable fixture.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;
use WTroiano\ProviderEvents\{Receiver, ReceiveRequest};

config([
    'services.classroom.secret' => 'fixture-only',
    'provider-events.queue.connection' => 'sync',
]);

$send = static function (string $session, string $secret = 'fixture-only'): int {
    $body = json_encode([
        'checkin' => '781', 'enrollment' => '54', 'session' => $session,
    ], JSON_THROW_ON_ERROR);
    $time = (string) time();
    $request = Request::create('/api/attendance', 'POST', content: $body);
    $request->headers->set('X-Sent-At', $time);
    $request->headers->set('X-Signature', hash_hmac('sha256', $time.'.'.$body, $secret));

    return app(Receiver::class)->callback(
        new ReceiveRequest($request, 'classroom'),
    )->getStatusCode();
};

Assert::assertSame(403, $send('lesson-7', 'wrong-key'));
Assert::assertSame(0, DB::table('provider_event_receipts')->count());
Assert::assertSame(200, $send('lesson-7'));
Assert::assertSame(200, $send('lesson-7'));
Assert::assertSame(409, $send('lesson-8'));
Assert::assertSame('completed', DB::table('provider_events')->sole()->status);
Assert::assertSame(3, DB::table('provider_event_receipts')->count());
Assert::assertSame('lesson-7', DB::table('attendance')->sole()->session);
```

Add a separate HTTP test through your real route for middleware, body integrity, account selection and the provider's response contract. Test the provider's published signature fixtures independently of your signing helper.

## Before deploying

- Send the same signed event concurrently through two requests. Verify one original, one logical event and one business effect. Repeat the same external ID under a second authorized scope and check isolation.
- Exercise a real asynchronous worker. Stop it after the host commits an effect and before a decision is recorded in a disposable environment. After lease expiry, run recovery and the retry. Verify one effect and the same application reference.
- Change map order, list order and schema version independently. Confirm normalization matches the [delivery cases](../resources/boost/skills/provider-events-integration/references/delivery-cases.md).
- Test missing registration, a disabled integration, an unsupported version and unavailable encryption keys. Verify no unauthorized work runs.
- Test stale review revisions and missing inspection authorization. Check that redacted responses and logs contain no provider evidence.
- Advance time through receipt, payload and identity retention. Verify unresolved conflicts protect evidence and cleanup cannot remove active work.

## Package development

From the package checkout run `composer install` and `composer test` with PHP 8.5 and PCOV. The aggregate checks Pint, Rector in dry-run mode, PHPStan, type coverage and the test suite with line coverage. Run `composer validate --strict` and `composer dump-autoload --optimize --strict-psr` for distribution checks.

The consumer workflow uses a Composer archive, a fresh Laravel 13 app and separate SQLite, MySQL and PostgreSQL jobs. The repository's `tests/smoke.sh` is for a disposable app only. It edits the fixture, migrates tables and starts competing processes. A separate Boost check exercises third-party discovery in the SQLite fixture. No application needs Boost to handle events.
