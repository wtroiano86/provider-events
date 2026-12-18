# Changelog

## v1.1.0 — 2026-12-18

- Add [scoped search, event details and redacted evidence inspection](docs/event-search.md). Existing tables and encrypted evidence need no migration.
- Add an optional technical-only guard to `ResumeEvent` for exhausted attempts. Existing manual review calls retain their defaults.

## v1.0.0 — 2026-12-17

First stable release for PHP 8.5 and Laravel 13. The public PHP API starts at v1 and encrypted evidence uses storage format 1.

### Included

- Receive verified callbacks and browser returns through application-defined adapters. Keep a receipt for each accepted delivery, including duplicates and conflicts.
- Deliver scoped events to idempotent handlers with immediate or queued processing, bounded retries and scheduled recovery.
- Review held events and conflicting evidence through typed services. Monitor processing and preview retention work before pruning.
- Integrate using the [quick start](README.md), [public API](docs/api.md) and optional [Laravel Boost skills](docs/boost.md).

### Reliability and compatibility

- Recheck lease expiry after acquiring write access so a blocked worker cannot finalize an expired attempt.
- Honor the configured facts depth through encoding, comparison and queued delivery. Previously accepted evidence remains readable after lowering the intake limit.
- Count only exhausted processing attempts in `exhaustedHolds`, even when an application uses the same hold reason.
- Reject bare `--limit` options before recovery or pruning changes data, and reject Unicode whitespace-only identifiers and labels.
- Validate scheduling and retention intervals at boot, including the combined retry delay and dispatch grace.
- Start each processing lease after obtaining write access. Schedule retries at the first whole queue second on or after the stored deadline.
- Dispatch committed work independently of transactions on other database connections.
- Check both conflict payloads against the scoped event key and reject noncanonical pagination cursors.
- Keep case-distinct hold reasons separate in MySQL diagnostics.
- Roll back late attempt writes if a lease expires during the final SQL update.
- Preserve the committed immediate decision when the status refresh fails. Report unknown state as null when no reliable snapshot exists.
- Reject occurrence times that cannot round trip in the v1 UTC format.
- Rotate small pruning batches deterministically using a shared cache key. Previews leave the rotation unchanged.
- Block automatic JSON and PHP serialization of conflict comparisons. Hosts must select and redact fields explicitly.
- Reserve recovery dispatches after acquiring write access and recheck the reservation before publication.
- Emit processing notifications immediately after a successful claim commits, before loading evidence.
- Preserve numeric hold reason keys and empty maps as JSON objects in scoped and console reports.
- Require PDO exception mode for writes and verify one affected row per event and receipt insert. Silent or skipped writes cannot acknowledge delivery.
- Normalize stringified integer columns while preserving opaque labels, identifiers and references.
- Start resume scheduling and conflict review clocks after acquiring write access. Preserve the dispatch grace period and chronological review history under contention.
- Keep committed resumes successful when reservation renewal or queue publication fails. Recovery still reports dispatch failures.
- Recheck reservations after acceptance and retry listeners, preserving retry eligibility and skipping publication when recovery took over.
- Refresh initially held events after listeners so responders see synchronous dismissal. Fall back to the committed hold if the read fails.
- Preserve the original recovery deadline when a synchronous queue skips delayed retry publication.
- Read eligible counts, oldest deadlines and blocked counts together for each pruning action.
- Add the v1 public API, configuration, testing and troubleshooting guides plus optional Laravel Boost guidelines and integration and operations skills.
