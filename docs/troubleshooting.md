# Troubleshooting

Start with `php artisan provider-events:status` in a trusted operator context, or use [scoped diagnostics](configuration.md#monitoring). Record the integration, opaque receipt or event ULID, scope authorization and deployment time. Exclude signatures, bodies, decrypted evidence, changed paths and credentials from reports.

## HTTP symptoms

| Symptom | First checks |
| --- | --- |
| 404 | Confirm the application route exists and the exact integration key is registered and enabled in the web process |
| 403 | Compare signing bytes, freshness window, session binding and channel. A navigation-only return cannot submit events |
| 400 | Check the adapter's allowlist, UTF-8, ID byte lengths, UTC date range, facts types, depth and normalized size |
| 409 | Review the new receipt under the original scope. Compare the previous normalization contract before changing the adapter |
| 500 from a custom responder | Check the response implementation. Look up the delivery before considering a retry because acceptance may already have committed |
| 503 | Check adapter resolution, secret configuration, key availability, migrations, PDO exception mode and transaction middleware |
| 200 with pending work | Confirm the queue connection, queue name, worker and scheduler. A duplicate creates a receipt and leaves the original schedule intact |

For a signature mismatch, test against a synthetic signed fixture. Preserve the raw body and original encoding. Do not bypass verification to clear a backlog.

## Processing symptoms

| Observation | Safe next step |
| --- | --- |
| No worker receives a job | Compare cached web and worker settings. Check queue storage and process supervision. A synchronous queue runs initial jobs inline |
| Pending past the expected retry | Check the original eligibility deadline, dispatch grace and scheduler. Sync queues depend on recovery for delayed retries |
| Repeated expired leases | Compare handler runtime with worker timeout, lease and queue visibility. Verify the previous host effect before another attempt |
| `integration_unavailable`, `adapter_unavailable` or `handler_unavailable` | Restore the enabled registration and container bindings in every process, then restart workers |
| `unsupported_version` | Deploy a compatible reader and handler for the retained version before authorized resume |
| `unreadable_evidence` | Verify previous encryption keys and payload integrity. Preserve the row for investigation |
| `attempts_exhausted` | Examine the decision and lifetime attempts. Rule out a host-defined hold of the same name. Fix the cause before starting another cycle |
| `Stale` mutation | Reload the scoped summary. Another action may already have committed. Review the new revision before proceeding |
| Missing conflict comparison | Check the inspection binding and audit outcome, then verify receipt ID, scope, disposition and retention |
| Prune reports blocked work | Check open conflicts, retained payloads and child receipts. A later batch can remove an identity after dependencies clear |

Package warnings use `Provider Events failure` with a safe operation name such as `dispatch`, `listener` or `post_commit`. Check the relevant infrastructure independently. Protect application logs and exception reporters from sensitive inputs.

## Recovery procedure

1. Identify the affected scope and check business-side idempotency. Confirm whether the host already committed the effect.
2. Restore the underlying service, handler, keys or worker. Confirm scheduler health with `php artisan schedule:list` and the scheduler's actual execution logs.
3. An authorized operator can run `php artisan provider-events:recover --limit=25`. This operates across scopes and can run handlers inline. Check the exit code and failed count before repeating.
4. Recheck the scoped status and the host effect. Recovery skips held records. Use the [review procedures](operations.md#review) for those. Stop on repeated failures and preserve the original evidence.

Pruning is a separate operation. Preview with `php artisan provider-events:prune --limit=25`. A preview cannot guarantee that the same rows will still be eligible at execution time.
