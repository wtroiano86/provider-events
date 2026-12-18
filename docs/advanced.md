# Advanced integrations

All public classes below use `WTroiano\ProviderEvents`. Interfaces are in `Contracts`. Register class names in a service provider so cached configuration and queue workers load the same definitions. Keep request data out of shared adapter properties.

```php
$registry->register(new Integration(
    key: 'campus',
    adapter: CampusAdapter::class,
    handler: RecordAttendance::class,
    callback: Mode::Immediate,
    browserReturn: Mode::Queued,
    supportedVersions: [1, 2],
));

$scope = new Scope(tenant: $organization->code, account: $campus->code);
return $receiver->browserReturn(new ReceiveRequest($request, 'campus', $scope));
```

Resolve the organization and campus from trusted host state. Case and leading zeros matter. Omitted scope matches only null tenant and null account. The route chooses the channel. The adapter receives `AdapterRequest` with the original request and a context containing the integration, scope, channel and mode.

Callbacks default to queued. Choose immediate only for short, bounded work that must run before the response. Both paths use the same leases and retry budget. The handler receives `Delivery` with the original event, lifetime attempt, first receipt time, integration, scope, internal ID and stable event key. Return `Decision::applied($reference)`, `ignored($reason)`, `rejected($reason)` or `held($reason)`. Throw for transient failures. Use short machine codes and opaque references. Never put secrets in these fields.

## Normalization

Verify the provider protocol before using any data. Derive a stable event ID from verified identifiers when needed or reject. Use distinct IDs for different actions on an activity. IDs are limited to 255 UTF-8 bytes. Facts are string-keyed maps of nulls, strings, booleans, integers, lists and nested maps. Represent decimals as strings. Keep timestamps stable across retries. The default limits are 65,536 bytes of normalized JSON and 16 container levels including the root.

The event key includes tenant, integration, account and event ID. The fingerprint includes kind, activity, UTC occurrence and all facts. Map order is irrelevant. List order, null versus absent fields and leading zeros matter. A schema version change alone is a duplicate. Adding a fact creates a conflict even after payload expiry. Use `Events::forActivity(new ActivityQuery('campus', $activityId, $scope))` to correlate events without assuming business order.

## Browser returns and responses

Browser returns default to `Mode::NavigationOnly`. Verify the provider response and host-issued state against the intended session, scope and activity. Return `Inbound::forbidden('invalid_binding')` on mismatch. Only an explicitly enabled event mode may submit an event. A redirect alone cannot establish ownership or authorize an effect.

For navigation, translate a verified status to a symbolic key such as `Inbound::navigation(new NavigationContext('survey.completed'))`. Implement `Contracts\RespondsToRequests` on the adapter for custom acknowledgements. This example uses the default navigation-only mode.

```php
public function respond(Result $result): \Symfony\Component\HttpFoundation\Response
{
    return match ($result->outcome) {
        Outcome::Navigation => match ($result->navigation?->destination) {
            'survey.completed' => redirect()->route('surveys.thanks'),
            'survey.disqualified' => redirect()->route('surveys.ineligible'),
            'survey.terminated' => redirect()->route('surveys.ended'),
            default => response()->noContent(),
        },
        Outcome::Accepted, Outcome::Duplicate => response('OK', 200),
        Outcome::Conflict => response('', 409),
        Outcome::Rejected => response('', 400),
        Outcome::Forbidden => response('', 403),
        Outcome::Unavailable => response('', 503),
    };
}
```

Use only approved routes with independent authorization. The default responder gives 204 for navigation and empty 200 for acceptance or duplicates. Other status codes match the example. Missing or disabled integrations return 404. Responder exceptions return 500 without replay. Conflicts disclose only the new receipt ID, safe reason, outcome and trusted context. A rejected application decision still acknowledges valid evidence.

## Evidence and response boundaries

Supply occurrence times that round trip as UTC with a four-digit year and six fractional digits. The receiver rejects unsupported dates before creating an event or receipt, including dates whose offset moves them into year 10000.

If a status refresh fails after acceptance, an immediate response can still carry the committed decision, reason and reference. When the receiver has no reliable state snapshot, the status and decision are null. Acknowledge durable acceptance using the delivery outcome. A missing status gives no assurance that processing is pending.
