---
name: provider-events-operations
description: Diagnose pending or held wtroiano/provider-events deliveries, configure Laravel workers and recovery, review conflicting receipts, or plan evidence retention and pruning.
---

# Operate Provider Events

Start with read-only diagnostics. Identify the environment and authorized scope. Use `app(\WTroiano\ProviderEvents\Diagnostics::class)->status(new \WTroiano\ProviderEvents\StatusQuery($integration, $scope))` for scoped reporting. The Artisan commands operate across scopes. Do not run a mutation based only on a diagnostic request.

## Trace delivery

- Use `Events::search` with an `EventSearch` built from host-authorized `StatusQuery` pairs. Read `Events::details` and `Receipts::forEvent` in the exact scope. Bind `Contracts\EventEvidencePolicy` for authorized, redacted `EventInspector::inspect` calls.
- For exhausted technical failures check `technicalRetryEligible` and pass `technicalOnly: true` to `ResumeEvent` with the reviewed revision. A general resume can also release application holds.
- For pending work compare the oldest age with configured backoff and grace. Check worker connection, queue name, scheduler and failed jobs. A sync queue leaves delayed retries for recovery. An HTTP 200 alone says nothing about handler completion.
- For expired leases inspect handler latency, worker timeout, queue reservation timeout and package lease. Confirm host idempotency before recovery. Recovery can execute a handler inline on sync queues.
- For holds load `Events::held` with a scoped `ReviewQuery`. Check enabled registration, supported versions, readable evidence, handler binding and previous effects before resuming. Reload after `Stale`. A committed `Changed` resume may still need recovery after queue failure.
- For conflicts load `Receipts::openConflicts`. Follow the [review and retention checklist](references/review.md). Use the service methods and preserve evidence. Never modify rows or invoke internal jobs directly.

## Verify the outcome

For authorized recovery run `php artisan provider-events:recover --limit=100`. Check exit status and examined, changed, skipped and failed totals. A changed reservation does not prove completion. Recheck the scoped event and host effect. Stop on repeated failures and report the safe operation name and opaque identifiers. Keep decrypted evidence and exception payloads out of tickets.

See `vendor/wtroiano/provider-events/docs/operations.md` for the typed review requests and `docs/configuration.md` in the same package for settings.
