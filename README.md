# Provider Events for Laravel

Receive signed callbacks, keep a receipt for each verified delivery, and deliver each logical event to an idempotent application handler. The application owns verification, authorization and business effects.

## Documentation

| Goal | Guide |
| --- | --- |
| Receive a signed callback and send a duplicate | [Record a check-in](#record-a-check-in) |
| Integrate tenants, browser returns and custom responses | [Advanced integrations](docs/advanced.md) |
| Find service methods, request fields, outcomes and notifications | [Public API](docs/api.md) |
| Set queue budgets, retry limits and retention | [Configuration and monitoring](docs/configuration.md) |
| Search events, inspect evidence and retry technical failures | [Event search](docs/event-search.md) |
| Inspect conflicts, resume holds and prune evidence | [Operations](docs/operations.md) |
| Verify a delivery and test failure modes | [Testing](docs/testing.md) |
| Diagnose HTTP errors and stuck deliveries | [Troubleshooting](docs/troubleshooting.md) |
| Install agent guidelines and both skills | [Laravel Boost](docs/boost.md) |
| Change schemas or rotate encryption keys | [Upgrading](docs/upgrading.md) · [Changelog](CHANGELOG.md) |

## Record a check-in

The v1.1.0 guide targets Laravel 13, PHP 8.5 and the mbstring extension. Use the registry command below when v1 is available in your Composer repository.

```sh
composer require wtroiano/provider-events:^1.1
php artisan vendor:publish --tag=provider-events-migrations
php artisan migrate
```

For an untagged checkout, use a local path repository instead of the registry command. Replace the example path, then run the publish and migrate commands above.

```sh
composer config repositories.provider-events path ../provider-events
composer require 'wtroiano/provider-events:@dev'
```

Runtime dependencies are individual Illuminate and Symfony components. Laravel 13 satisfies the Illuminate requirements through Composer. The development suite pulls in the full framework through Orchestra Testbench.

Discovery registers `WTroiano\ProviderEvents\ProviderEventsServiceProvider`. If discovery is disabled, add it to `bootstrap/providers.php`. Configuration publishing is optional with `php artisan vendor:publish --tag=provider-events-config`. Use a transactional database with foreign keys enabled and a stable Laravel application key.

Copy the fictional [adapter](examples/ClassroomAdapter.php), [handler](examples/RecordAttendance.php) and [registration](examples/ClassroomServiceProvider.php) into `app/`. Add `App\ClassroomServiceProvider::class` to `bootstrap/providers.php`. Copy the [attendance migration](examples/create_attendance.php) into `database/migrations/2026_12_01_000001_create_attendance.php` and run `php artisan migrate` again.

In `config/services.php` add `'classroom' => ['secret' => env('CLASSROOM_SECRET')],` and supply a random shared secret in your environment. The adapter checks freshness and the HMAC of the timestamp and original body before accepting three allowlisted fields. The handler uses a unique delivery key so a retry after a host commit returns the original attendance ID.

Register this route in your application's stateless API routes. A fresh Laravel app can enable `routes/api.php` with the `api` argument of `withRouting` in `bootstrap/app.php`. Limit request size at the HTTP boundary.

```php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use WTroiano\ProviderEvents\{ReceiveRequest, Receiver};

Route::post('/attendance', function (Request $request, Receiver $receiver) {
    return $receiver->callback(new ReceiveRequest(
        request: $request,
        integration: 'classroom',
    ));
});
```

Set `QUEUE_CONNECTION=database`, migrate the Laravel jobs table and run `php artisan queue:work database --timeout=60 --tries=1`. A synchronous driver runs jobs during the request. Add recovery to `routes/console.php` and run the Laravel scheduler every minute.

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('provider-events:recover')->everyMinute()->withoutOverlapping();
```

With the same `CLASSROOM_SECRET` exported in your shell, send the check-in twice. Replace the local address if needed.

```sh
body='{"checkin":"781","enrollment":"54","session":"lesson-7"}'
sent=$(date +%s)
sig=$(php -r 'echo hash_hmac("sha256", $argv[1].".".$argv[2], getenv("CLASSROOM_SECRET"));' "$sent" "$body")
for attempt in 1 2; do
  curl -i -H "X-Sent-At: $sent" -H "X-Signature: $sig" \
    -H 'Content-Type: application/json' --data-binary "$body" \
    http://localhost:8000/api/attendance
done
php artisan provider-events:status
```

Both responses have HTTP 200 and an empty body. Expect one completed event, one original receipt, one duplicate receipt and one attendance row after the worker runs. A changed session with the same check-in ID yields HTTP 409 and a protected conflict receipt. Never wrap the receiver in a transaction on its database connection.

## Compatibility and verification

| PHP | Laravel | Database | Local evidence |
| --- | --- | --- | --- |
| 8.5 | 13 | SQLite | Testbench and installed consumer |
| 8.5 | 13 | MySQL 8.4 | Installed consumer and concurrent callbacks |
| 8.5 | 13 | PostgreSQL 18 | Installed consumer and concurrent callbacks |

These combinations were verified locally for v1.1.0. Run `composer install` and `composer test` for the package gates. The development constraint on PHPStan keeps the Pest type coverage plugin compatible. CI also installs the archive in an isolated Laravel application.

## License

Provider Events is distributed under the [MIT license](LICENSE).
