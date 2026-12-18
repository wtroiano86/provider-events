# Operations

Publish defaults with `php artisan vendor:publish --tag=provider-events-config`. See [all keys](../config/provider-events.php). The default connection and queue follow Laravel. Configure `queue.connection` and `queue.name` to override them. The package installs no schedules, public routes or middleware exceptions.

Run a worker and schedule recovery every minute. The default lease lasts 120 seconds. Keep work below the worker timeout, the timeout below the lease and the queue reservation timeout above the worker timeout. A 150-second handler can overlap another execution under the default lease. There is no heartbeat. Bound downstream timeouts or durably hand off long work in the host. Use the same event key on every attempt.

The lease starts once the worker has write access to the pending row. A worker checks the lease after acquiring write access and again after the final update, before committing. If the lease expired during SQL execution, the transaction rolls back without publishing a decision. If the lease expired while waiting, recovery owns the next transition. The handler may already have performed external work, so its effects must remain idempotent.

If multiple Laravel database queue workers share SQLite, set the SQLite connection’s `transaction_mode` to `IMMEDIATE` and rebuild cached configuration. With deferred transactions, two workers can select the same job and contend while upgrading to a write lock. The package leaves the host connection settings unchanged.

Each cycle allows five claims. Failure delays are 10, 60, 300 and 900 seconds, repeating the last for longer cycles. Recovery redispatches missed work after 60 seconds of grace and counts expired leases as failures. A sync queue leaves delayed work for recovery and keeps the original recovery deadline, even if a retry listener runs past it. For jobs the queue can publish, the publisher checks its reservation after synchronous acceptance and retry listeners return. If the grace period elapsed, it renews only the original reservation. If recovery already took over, the original publisher skips dispatch. Renewal leaves retry eligibility unchanged.

Dispatch failure after commit preserves acceptance. A committed resume returns `Changed` even if renewal or dispatch fails. The package logs a warning with the operation `dispatch` and leaves pending work for recovery. The recovery command counts publication errors as failures and exits nonzero.

For initially held events the responder sees the status after synchronous listeners run, including any dismissal. If the refresh fails, the responder receives the original committed hold and reason.

The database controls eligibility. Retry jobs use the first whole second at or after that deadline. After the package commits, it dispatches directly even when a different database connection has a transaction open.

```sh
php artisan provider-events:status
php artisan provider-events:recover --limit=100
php artisan provider-events:prune --limit=100
php artisan provider-events:prune --execute --limit=1000
```

Omit `--limit` to use `operations.batch_size`, or supply a value from 1 to 1000. A bare `--limit` fails before any changes. At boot the package checks that each deadline fits in signed Unix microseconds, including the combined backoff and dispatch grace.

Status covers all scopes for trusted operators. For an authorized scope use `app(Diagnostics::class)->status(new StatusQuery('classroom', $scope))`. The `exhaustedHolds` count includes only holds caused by exhausting processing attempts. An application decision with the same reason appears in `holdReasons` only. Each pruning action reports its eligible count, oldest overdue age and blocked count from one SQL statement. Separate actions may reflect changes committed between statements. Monitor expired leases, oldest pending age, exhaustion, conflict counts, completion latency and overdue pruning ages. Commands return nonzero for operational failures or invalid limits. Limits range from 1 to 1000 and default to 100. Preview performs no writes.

## Review

Use separate host permissions for listing, inspecting, acknowledging, resolving, resuming and dismissing. Authorize before every call and record actions and outcomes using opaque IDs. Keep mutations outside transactions on the package connection. All examples assume a trusted scope and authorized actor.

```php
$events = app(Events::class);
$receipts = app(Receipts::class);
$filter = new ReviewQuery('classroom', $scope, limit: 25);
$holds = $events->held($filter);
$conflicts = $receipts->openConflicts($filter);
```

Pages expose `items` and `nextCursor`. Reuse the cursor only with the same list, scope and filter. Limits are 1–100. Look up metadata with `Events::find(EventLookup)`, `Events::byKey(EventKeyLookup)`, `Receipts::find(ReceiptLookup)` or `Receipts::forEvent(ReceiptQuery)`. Cross-scope targets appear absent.

Bind `Contracts\AuthorizesConflictInspection` to a host implementation. Its `authorize(ConflictComparison $input): void` must audit attempts and check actor, integration, exact scope and receipt. Throw on denial or audit failure. Missing binding denies access. Audit the outcome before showing redacted evidence. Keep values and field names out of logs, sessions, queues and caches.

```php
$comparison = app(ConflictInspector::class)->compare(
    new ConflictComparison('classroom', $receiptId, $scope)
);
```

Check both availability values. If a decrypted provider ID does not match the stored event key for this scope, that side is unreadable. Expired originals and unreadable sides leave `changedFields` null. Otherwise paths identify top-level changes with JSON Pointer escaping. Compare schema versions independently. Inspection leaves review state unchanged.

```php
$receipts->acknowledgeConflict(new ReceiptLookup('classroom', $receiptId, $scope));
$receipts->resolveConflict(new ResolveConflict(
    'classroom', $receiptId, $scope, reason: 'reviewed', reviewerReference: $actorId,
));
```

Acknowledgement keeps evidence protected. Resolution may also occur directly. Neither replays the event. For a reviewed hold, choose one action after separate authorization. Audit the previous hold reason before dismissal.

```php
$result = $events->resume(new ResumeEvent('classroom', $held->id, $held->revision, $scope));
// Alternatively, close an irrecoverable hold permanently.
$result = $events->dismiss(new DismissEvent(
    'classroom', $held->id, $held->revision, 'integration_retired', $scope,
));
```

Handle `Changed`, `NotFound`, `Ineligible` and `Stale` explicitly. Reload for fresh review after a stale result. Resume needs readable evidence and a compatible enabled integration. Dismissal works after retirement, preserves counters and never undoes host effects or closes conflicts.

## Retention and monitoring

Ordinary receipts expire 30 days from arrival, conflicts 30 days from resolution. Completion or dismissal starts 30 days of payload retention and 365 days of identity protection. All days are 86,400 seconds. Configuration changes apply to future deadlines. Open conflicts protect remaining original evidence. Pending, processing and held events retain evidence indefinitely. Identity deletion requires cleared payload and no receipts. A later delivery can then execute again.

At 10,000 events and 10,000 receipts per day allow at least 30,000 actions daily. A shared batch of 1,000 every 30 minutes allows 48,000 candidates per day. Add capacity for duplicates, failures and catch-up. Schedule with `Schedule::command('provider-events:prune --execute --limit=1000')->everyThirtyMinutes()->withoutOverlapping()`. For catch-up cap iterations and stop on failure, zero progress or no eligible rows. Investigate blocked counts separately.

Lifecycle notifications under `WTroiano\ProviderEvents\Events` are best effort after commit. Subscribe to `ProviderEventAccepted`, `ProviderEventProcessing`, `ProviderEventRetryScheduled`, `ProviderEventHeld`, `ProviderEventCompleted` and `ProviderEventConflictDetected`. Correlate by internal ID and lifetime attempt. Provide separate durable auditing where required.

### Small pruning batches

For limits of one or two, each execution rotates the starting action through payload, receipt and identity. With a sustained mixed backlog, every action gets first choice once per three executions. Empty actions give their slots to eligible work. Preview reads the next order without advancing it.

Use the same persistent, lock-capable Laravel cache store and prefix across scheduler processes for these limits. The default Laravel database cache works with its cache and lock tables migrated. The rotation stores only the next action name per package database and table prefix. Clearing or evicting this key restarts the cycle. An in-memory array store cannot carry it across processes. If the order cannot be reserved, the command fails before pruning. Limits of three or more need no cache coordination.

### Evidence presentation and reporting

An authorized `EvidenceComparison` is request-local. Native PHP serialization, JSON encoding and passing the comparison directly to a Laravel JSON response throw `LogicException`. After authorization and auditing, select only the fields the operator is allowed to see. Treat changed field names as sensitive. For example, a view that needs only availability can receive `['original' => $comparison->originalAvailability->value, 'incoming' => $comparison->incomingAvailability->value]`. Never pass the comparison itself to a queue, logger or cache.

`holdReasons` remains an array in PHP. Both the status command and JSON-encoded scoped reports expose it as an object, including `{}` for no holds and `{"0":1}` for one hold with reason `0`.

Recovery starts the redispatch grace period after acquiring write access. If a reservation has already expired by the time the transaction returns, recovery tries to reserve once more. Repeated expiry reports a failed candidate and leaves the event eligible for a later run. Processing notifications describe committed claims, even if a subsequent evidence read fails before handler invocation.

### Database connection settings

Leave the package connection in Laravel’s default PDO exception mode (`PDO::ERRMODE_EXCEPTION`). The package refuses writes under silent or warning mode without changing the host connection. Event delivery then returns unavailable (HTTP 503 by default). Acceptance checks that each event and receipt insert affects exactly one row, including when a database trigger silently skips an insert.

`PDO::ATTR_STRINGIFY_FETCHES` is supported. Integer counters, versions and UTC microseconds must be valid decimal integers within the PHP integer range. Textual identifiers and references retain leading zeros.

Resume validates the evidence and handler before locking the held revision. It schedules dispatch after obtaining write access and rechecks the reservation after commit. Review timestamps likewise follow acquisition of the scoped receipt lock. Resolution never predates receipt or acknowledgement, and the stored resolution time starts receipt retention.
