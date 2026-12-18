# Public API for v1

[Start with a callback](../README.md) · [Advanced integrations](advanced.md) · [Operations](operations.md)

Resolve services from Laravel's container. Public types use `WTroiano\ProviderEvents`. Interfaces live under `Contracts` and lifecycle notifications under `Events`. The public `Events` service and the `Events` namespace share a name. The `Internal` namespace, queue job and table layout are implementation details.

## Registration and receipt

`Registry::register(Integration $integration)` registers one unique key. `enabled(string $key)` returns the enabled definition or null. Invalid definitions throw `InvalidArgumentException`. Supply an adapter and handler class implementing the corresponding contracts. Register them for HTTP, console and worker processes.

| Integration argument | Meaning | Default |
| --- | --- | --- |
| `key` | Stable integration label, up to 100 characters | Required |
| `adapter` | Class implementing `Contracts\Adapter` | Required |
| `handler` | Class implementing `Contracts\Handler` | Required |
| `callback` | `Mode::Queued` or `Mode::Immediate` | `Queued` |
| `browserReturn` | Either event mode or `Mode::NavigationOnly` | `NavigationOnly` |
| `enabled` | Controls intake and handler availability | `true` |
| `supportedVersions` | Nonempty list of distinct integers from 1 through 2147483647 | `[1]` |

`Receiver::callback(ReceiveRequest $input)` and `Receiver::browserReturn(ReceiveRequest $input)` return Symfony HTTP responses. Pass the original Illuminate request, integration key and optional `Scope(tenant, account)`. Both scope labels default to null and accept up to 100 characters each. Derive them from trusted application state. Null matches null exactly.

`Adapter::parse(AdapterRequest $input): Inbound` receives `request` and `context`. The context includes `integration`, `scope`, `channel` and `mode`. Verify authenticity and ownership before constructing evidence.

| Adapter result | Default response | Storage effect |
| --- | --- | --- |
| `Inbound::event($event)`, first delivery | 200 Accepted | Event and original receipt, including initially held versions |
| Same identity and fingerprint | 200 Duplicate | Duplicate receipt only |
| Same identity and divergent fingerprint | 409 Conflict | Protected conflict receipt with incoming evidence |
| `Inbound::navigation($context)` or `navigation()` | 204 Navigation | None |
| `Inbound::rejected($reason)` or invalid normalized evidence | 400 Rejected | None |
| `Inbound::forbidden($reason)` or forbidden channel | 403 Forbidden | None |
| Missing or disabled integration | 404 | None |
| Unavailable adapter, verification exception or acceptance failure | 503 Unavailable | No durable acknowledgement |

These are default HTTP codes and package outcomes. A callback cannot navigate. A navigation-only browser return cannot deliver evidence. `NavigationContext(destination)` accepts a symbolic key matching `[a-z][a-z0-9_.-]{0,99}`. Map it to a host-approved destination.

An adapter may implement `Contracts\RespondsToRequests::respond(Result $result)`. Return a Symfony response. Error outcomes retain an error status even if a responder tries to return success. An exception from the responder yields 500 and leaves committed work intact. Missing integrations bypass the responder.

`Result` contains `context` and `outcome` plus nullable `receiptId`, `eventId`, `reason`, `reference`, `status`, `decision` and `navigation`. Use `outcome` for transport acknowledgement. Status is an observation and may change before the client receives it. Conflict results withhold the original event ID and processing state. See [response examples](advanced.md#browser-returns-and-responses).

## Identity and evidence

| Value | Use |
| --- | --- |
| `ProviderEvent::eventId` | Verified external event identity, up to 255 UTF-8 bytes |
| `ProviderEvent::activityId` | Optional correlation ID, up to 255 UTF-8 bytes |
| `Delivery::eventKey` | Stable 64-character lowercase hex hash of integration, scope and event ID. Use as a host idempotency key |
| `Delivery::id` and `Result::eventId` | Internal logical event ULID |
| `Result::receiptId` | Internal ULID for this delivery, including duplicates and conflicts |

`ProviderEvent(eventId, kind, activityId: null, occurredAt: null, facts: [], version: 1)` accepts a kind of up to 150 characters and an optional `DateTimeImmutable`. Use valid UTF-8 text without NULs or blank identifiers. Preserve case and leading zeros. See [normalization](advanced.md#normalization) before changing facts or versions. Payload encryption covers provider evidence. Treat labels, kinds, reasons, opaque references, lookup hashes and timestamps as operational metadata. Keep secrets and personal details out of them.

## Execution

`Contracts\Handler::handle(Delivery $delivery): Decision` receives `id`, `eventKey`, `event`, `integration`, `scope`, lifetime `attempt` and first `receivedAt`. A worker can lose its lease after an external effect. Use a unique host key or downstream idempotency mechanism across retries and resumes.

| Handler behavior | Status | Decision and next step |
| --- | --- | --- |
| `Decision::applied($reference)` | Completed | Applied, optional opaque reference |
| `Decision::ignored($reason)` | Completed | Ignored, no retry |
| `Decision::rejected($reason)` | Completed | Rejected, no retry |
| `Decision::held($reason)` | Held | Held for operator review |
| Throws or lease expires | Pending or Held | Retry with backoff, then hold on exhaustion |

A package hold such as `unsupported_version` can have a null decision. `Processing` identifies a leased attempt. `Dismissed` closes a held event permanently. Reason codes match `[a-zA-Z0-9][a-zA-Z0-9._-]{0,99}`. Application and reviewer references allow up to 255 characters.

## Scoped queries

For multiple authorized scopes, richer details, retained evidence and technical retries, see [Event search and inspection](event-search.md).

All inputs below start with `integration`. Pass the exact `scope` after any ID or key. Page queries also accept `limit` (default 50, range 1–100) and `cursor` (default null). Lookups return null for missing or out-of-scope records. Invalid inputs and malformed or mismatched cursors raise `InvalidArgumentException`.

| Service method | Input | Result |
| --- | --- | --- |
| `Events::find` | `EventLookup(integration, id, scope)` | `?EventSummary` |
| `Events::byKey` | `EventKeyLookup(integration, eventKey, scope)` | `?EventSummary` |
| `Events::held` | `ReviewQuery(integration, scope, limit, cursor)` | `EventPage` |
| `Events::forActivity` | `ActivityQuery(integration, activityId, scope, limit, cursor)` | `EventPage` |
| `Receipts::find` | `ReceiptLookup(integration, id, scope)` | `?ReceiptSummary` |
| `Receipts::forEvent` | `ReceiptQuery(integration, eventId, scope, limit, cursor)` | `ReceiptPage` |
| `Receipts::openConflicts` | `ReviewQuery(integration, scope, limit, cursor)` | `ReceiptPage` |
| `Diagnostics::status` | `StatusQuery(integration, scope)` | `StatusReport` |

These are instance methods. After authorization, page through a single activity as follows.

```php
use WTroiano\ProviderEvents\{ActivityQuery, Events};

$events = app(Events::class);
$cursor = null;
do {
    $page = $events->forActivity(new ActivityQuery(
        'classroom', $activityId, $scope, limit: 25, cursor: $cursor,
    ));
    foreach ($page->items as $event) {
        $summaries[$event->id] = $event->status->value;
    }
    $cursor = $page->nextCursor;
} while ($cursor !== null);
```

`EventSummary` exposes `id`, `status`, `decision`, `reason`, `revision`, `attempts`, `receivedAt`, `availableAt`, `completedAt`, `dismissedAt` and `dismissalReason`. `ReceiptSummary` exposes `id`, parent `eventId`, `disposition`, `channel`, `reason`, `receivedAt`, `incomingVersion`, `originalVersion`, `conflictStatus`, `acknowledgedAt`, `resolvedAt`, `resolutionReason` and current `eventStatus`. Pages sort by descending receipt time and then descending ULID. Treat the cursor as opaque and reuse it only for the same query. A page is a live view. Recheck the revision before acting.

## Review and inspection

Authorize each operation separately. See [review procedures](operations.md#review) for code and audit responsibilities.

| Service method | Input after integration | Effect |
| --- | --- | --- |
| `Events::resume` | `ResumeEvent` with `eventId, expectedRevision, scope, technicalOnly = false` | Reset cycle budget and queue a compatible hold |
| `Events::dismiss` | `DismissEvent` with `eventId, expectedRevision, reason, scope` | Permanently close the hold |
| `Receipts::acknowledgeConflict` | `ReceiptLookup` with `id, scope` | Mark an unresolved conflict acknowledged |
| `Receipts::resolveConflict` | `ResolveConflict` with `receiptId, scope, reason, reviewerReference` | Close an open conflict and start receipt retention |

Each returns `MutationResult`. Inspect `outcome` for `Changed`, `NotFound`, `Ineligible` or `Stale`. Reason and reviewer reference are optional for resolution. Neither conflict action changes the original decision.

`ConflictInspector::compare(new ConflictComparison($integration, $receiptId, $scope))` requires a bound `Contracts\AuthorizesConflictInspection` implementation. Authorization runs before lookup. An absent binding raises `AuthorizationException`. After authorization, a missing scoped conflict returns null. `EvidenceComparison` includes original and incoming versions, availability (`Available`, `Expired` or `Unreadable`), nullable events and nullable `changedFields`. JSON and native serialization throw. Present only explicitly approved redacted values during the authorized request.

## Lifecycle notifications

Listen under `WTroiano\ProviderEvents\Events`. Each notification carries `eventId`, `integration`, `revision`, lifetime `attempts` and `at`. Delivery is best effort after the corresponding commit. A listener may fail or see later state. Keep durable business effects in the handler.

| Notification | Additional fields |
| --- | --- |
| `ProviderEventAccepted` | `receiptId` |
| `ProviderEventProcessing` | None |
| `ProviderEventRetryScheduled` | `reason`, `availableAt` |
| `ProviderEventCompleted` | `decision`, `reason` |
| `ProviderEventHeld` | `decision`, `reason` |
| `ProviderEventConflictDetected` | `receiptId`, `reason` |

A duplicate records a receipt without another acceptance notification. A processing notification confirms a claim. The handler may still be unavailable or the lease may expire. Use [diagnostics](configuration.md#monitoring) to reconcile state.
