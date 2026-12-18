# Configuration and monitoring

[Quick start](../README.md) · [Operations](operations.md) · [Troubleshooting](troubleshooting.md)

The service provider loads [defaults](../config/provider-events.php) automatically. To customize them, run `php artisan vendor:publish --tag=provider-events-config` in the application. Edit `config/provider-events.php`. Use actual integers for numeric settings. Laravel reads environment variables as strings in many cases.

## Settings

Paths below are relative to `provider-events`. For example, read the lease with `config('provider-events.processing.lease')`.

| Key | Default | Meaning |
| --- | --- | --- |
| `connection` | `null` | Laravel database connection for package records |
| `queue.connection` | `null` | Laravel queue connection for published jobs |
| `queue.name` | `null` | Queue on that connection |
| `processing.max_attempts` | 5 | Claims per processing cycle, including the first |
| `processing.backoff` | `[10, 60, 300, 900]` | Seconds after successive failures. The final entry repeats |
| `processing.lease` | 120 | Seconds a claimed attempt owns the event |
| `processing.dispatch_grace` | 60 | Seconds after eligibility before recovery may reserve pending work |
| `operations.batch_size` | 100 | Default limit for recovery and pruning, from 1 through 1000 |
| `retention.payload_days` | 30 | Original evidence lifetime after completion or dismissal |
| `retention.receipt_days` | 30 | Receipt lifetime from arrival or conflict resolution |
| `retention.identity_days` | 365 | Deduplication window after completion or dismissal |
| `limits.payload_bytes` | 65536 | Maximum encoded normalized event size before encryption |
| `limits.facts_depth` | 16 | Maximum nested container depth including the facts root |

Null connections and queue names inherit Laravel defaults. Overrides must be nonblank strings. Use positive integers for durations, limits and counts. Backoff must be a nonempty list of positive integer seconds and replaces the entire default list. Identity retention must cover payload retention. Deadlines, including backoff plus grace, must fit in signed microseconds. Invalid configuration can prevent boot.

## Example worker budget

For a dedicated queue, merge these entries into the published configuration. This example assumes a Laravel database queue connection named `database` with a host `retry_after` of 180 seconds.

```php
return [
    'queue' => ['connection' => 'database', 'name' => 'provider-events'],
    'processing' => [
        'max_attempts' => 4,
        'backoff' => [15, 60, 300],
        'lease' => 120,
        'dispatch_grace' => 60,
    ],
];
```

```sh
php artisan config:cache
php artisan queue:restart
php artisan queue:work database --queue=provider-events --timeout=60 --tries=1
```

Run the worker under the host's process supervisor. Keep handler time below 60 seconds in this example. The package owns the attempt budget. A handler failure at 12:00:00 first becomes eligible at 12:00:15. If publication fails, recovery may reserve it from 12:01:15 at the next scheduled run. A missed job can wait longer if the scheduler or worker is down.

Use a transactional connection with foreign keys and PDO exception mode. If choosing another package connection, apply the published migrations to that database and keep worker and web configuration aligned. The package requires a top-level transaction for writes. Exclude receiver routes from middleware that wraps the same connection in a transaction. A handler may open and finish its own application transaction before returning.

## Monitoring

`php artisan provider-events:status` emits global JSON. For a host-authorized tenant or account, use the scoped service.

```php
use WTroiano\ProviderEvents\{Diagnostics, Scope, StatusQuery};

$report = app(Diagnostics::class)->status(new StatusQuery(
    'classroom', new Scope(tenant: $organization->code, account: $campus->code),
));
```

| StatusReport property | Interpretation |
| --- | --- |
| `statuses` | Logical event counts by processing status |
| `dispositions` | Original, duplicate and conflict receipt counts |
| `holdReasons` | Held counts keyed by case-sensitive reason. JSON preserves numeric keys |
| `conflictStatuses` | Unresolved, acknowledged and resolved counts |
| `exhaustedHolds` | Package attempt exhaustion, excluding same-named application decisions |
| `expiredLeases` | Processing attempts whose lease has elapsed |
| `oldestPendingAgeSeconds` | Age since first receipt of the oldest pending event, including backoff |
| `meanCompletionLatencyMs` | Mean elapsed time from receipt to completion for retained completed events |
| `pruning` | Per-action summaries for `payload`, `receipt` and `identity` |

Age and latency can be null when the relevant population is empty. Each `PruningStatus` contains `eligible`, `oldestOverdueSeconds` and `blocked` from one statement. A null overdue age means no eligible rows. Different actions and report sections can observe different commits. Counts describe retained data and can decrease after pruning. Capture periodic snapshots for historical trends.

Investigate growing pending age alongside backoff, expired leases and worker health. A rising conflict count after an adapter deployment can indicate normalization drift. Review blocked evidence before increasing pruning throughput. See [retention and monitoring](operations.md#retention-and-monitoring).
