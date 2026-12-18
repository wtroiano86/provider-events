# Review and retention checklist

1. Verify permissions separately for listing, comparing, acknowledging, resolving, resuming and dismissing. Audit the actor, action, exact scope, opaque IDs and outcome. An omitted scope is never a wildcard.
2. Bind `Contracts\AuthorizesConflictInspection` before calling `ConflictInspector::compare`. Deny on audit failure. Check both availability values before comparing. A null field list means comparison was unavailable. Never serialize or log the comparison, including field paths.
3. Acknowledge to keep a conflict open with protected evidence. Resolve only after the host has made its decision. Resolution starts receipt expiry and does not replay a handler. Reconcile external effects separately.
4. For held events use the reviewed revision and one of `ResumeEvent` or `DismissEvent`. Dismissal is permanent and cannot reverse an effect. Keep previous encryption keys while retained evidence needs them.
5. Preview global cleanup with `php artisan provider-events:prune --limit=100`. Verify retention obligations, blocked counts and replay risk before an authorized `--execute` run. Identity deletion permits redelivery as a new event. Check progress after each bounded batch and stop on errors or no progress.
