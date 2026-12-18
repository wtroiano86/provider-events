# Event search and inspection

The host authenticates the caller and authorizes each operation. Use a trusted source to build the allowed integration and scope pairs on every request. Never accept this list from a client. A search result or cursor grants no permission to read details, inspect evidence or retry work.

## Search

Each `StatusQuery` identifies one exact pair. An omitted scope matches only a null tenant and null account. In this example the host has authorized both pairs for the current caller.

```php
use WTroiano\ProviderEvents\{Events, EventSearch, Scope, Status, StatusQuery};

$allowed = [
    new StatusQuery('catalog', new Scope('north', 'main')),
    new StatusQuery('directory', new Scope('south', 'archive')),
];

$events = app(Events::class);
$page = $events->search(new EventSearch(
    authorized: $allowed,
    status: Status::Held,
    receivedFrom: new DateTimeImmutable('2026-12-01T00:00:00Z'),
    receivedBefore: new DateTimeImmutable('2027-01-01T00:00:00Z'),
    limit: 25,
    cursor: $cursor ?? null,
));

foreach ($page->items as $item) {
    $ids[] = $item->summary->id;
}
$next = $page->nextCursor;
```

`EventSearch` accepts 1–100 authorized pairs. If no pairs are authorized, deny the request or return an empty result in the host. Repeated pairs are collapsed. Optional filters intersect with the authorized set and with one another.

| Argument | Match |
| --- | --- |
| `integration`, `tenant`, `account` | Exact labels within the permitted pairs. Null filters add no constraint |
| `id`, `externalId`, `activityId` | Internal ULID, provider ID and correlation ID respectively. External identifiers use scoped hashes and remain searchable after payload pruning |
| `kind`, `status`, `decision`, `reason` | Exact kind, `Status`, `DecisionType` and processing reason code |
| `receivedFrom`, `receivedBefore` | First receipt time as `DateTimeImmutable`, inclusive start and exclusive end with microsecond precision |
| `technicalFailure` | True selects pending handler or lease failures and exhausted holds with no application decision. False excludes those rows |
| `hasConflicts` | True requires at least one retained conflict receipt, including resolved conflicts. False excludes such events |

Both boolean filters default to null. For unsupported versions or unreadable evidence, filter by the specific hold reason. Use `Receipts::openConflicts` for unresolved and acknowledged conflicts.

`EventSearchPage` contains `items` and nullable `nextCursor`. Each `EventListing` contains `integration`, `scope`, `kind`, schema `version`, nullable `occurredAt` and the existing [EventSummary](api.md#scoped-queries). Listing reads metadata only. Keep labels, kinds, reasons and references free of secrets.

Pages use descending first receipt time and ULID. Each scope contributes at most `limit + 1` candidates before merging. The default limit is 50, with a range of 1–100. Reuse the encrypted cursor with the same effective scopes and filters. Invalid cursors, limits and date ranges raise `InvalidArgumentException`. Results are live and can change between calls.

## Details and receipts

After authorizing the exact integration, scope and internal ID, load the event and page through its retained receipts separately.

```php
use WTroiano\ProviderEvents\{EventLookup, Events, ReceiptQuery, Receipts};

$lookup = new EventLookup($integration, $id, $scope);
$details = app(Events::class)->details($lookup);
abort_if($details === null, 404);

$summary = $details->event->summary;
$history = app(Receipts::class)->forEvent(
    new ReceiptQuery($integration, $id, $scope, limit: 25, cursor: $receiptCursor ?? null),
);
```

`EventDetails` includes the listing as `event`, stable `eventKey`, optional `activityKey`, applied `reference`, `cycleAttempts`, `leaseExpiresAt`, `payloadExpiresAt` and `technicalRetryEligible`. The summary carries lifetime attempts, revision, processing state and timestamps. Eligibility can check evidence integrity and resolve the handler without invoking it. Missing and out-of-scope rows return null. Use each receipt’s `disposition` to distinguish the original, duplicates and conflicts. Follow `$history->nextCursor` for older receipts. [Conflict comparison](api.md#review-and-inspection) has its own authorization contract.

## Inspect retained evidence

Raw provider and activity IDs are stored with the normalized facts in encrypted evidence. Bind `Contracts\EventEvidencePolicy` in the host service provider. This example uses an ability defined by the host and allows only two fields. Adapt the projection to the caller, including any approved facts.

```php
use Illuminate\Support\Facades\Gate;
use WTroiano\ProviderEvents\Contracts\EventEvidencePolicy;
use WTroiano\ProviderEvents\{EventLookup, ProviderEvent};

final class InspectionPolicy implements EventEvidencePolicy
{
    public function authorize(EventLookup $input): void
    {
        Gate::authorize('inspect-event-evidence', $input);
    }

    public function redact(EventLookup $input, ProviderEvent $event): array
    {
        return ['externalId' => $event->eventId, 'activityId' => $event->activityId];
    }
}
```

```php
public function register(): void
{
    $this->app->bind(\WTroiano\ProviderEvents\Contracts\EventEvidencePolicy::class, InspectionPolicy::class);
}
```

```php
use WTroiano\ProviderEvents\{EventInspector, EvidenceAvailability};

$evidence = app(EventInspector::class)->inspect($lookup);
if ($evidence?->availability === EvidenceAvailability::Available) {
    $approvedFields = $evidence->fields;
}
```

An absent binding raises `AuthorizationException`. The policy must throw on denial. Authorization runs before lookup and redaction runs only after successful integrity checks. Policy exceptions propagate. A missing or out-of-scope event returns null. Existing events, including holds, return `EventEvidence`. Only `Available` has fields. `Expired` means terminal payload pruning has cleared the evidence and deadline. `Unavailable` means the payload is otherwise absent. `Unreadable` means retained data failed decryption or validation. A passed deadline alone does not erase retained evidence, and open conflicts can delay pruning.

The result rejects JSON and PHP serialization. Present only approved fields during the authorized request. Keep evidence out of logs, queues, caches and sessions. Inspection does not extend retention.

## Retry exhausted technical failures

Authorize the retry separately. Use the revision the operator reviewed. Set `technicalOnly` in trusted code and never let the client turn it off.

```php
use WTroiano\ProviderEvents\{Events, ResumeEvent};

$result = app(Events::class)->resume(new ResumeEvent(
    integration: $integration,
    eventId: $id,
    expectedRevision: $reviewedRevision,
    scope: $scope,
    technicalOnly: true,
));
```

`technicalRetryEligible` is a snapshot. The mutation rechecks the revision, held status, absence of a lease, null decision, `attempts_exhausted` reason, readable evidence and handler availability. Even an application hold with the same reason is excluded. Pending failures follow scheduled recovery. Processing, completed and dismissed events cannot be retried.

A `Changed` outcome starts a fresh cycle, preserving identity, lifetime attempts and receipt history. Dispatch can run synchronously or require recovery. Reload after `Stale`, stop on `Ineligible` and treat `NotFound` as absent in the authorized scope. The default `technicalOnly: false` preserves the broader [manual hold review](operations.md#review) operation. Give that operation its own authorization.
