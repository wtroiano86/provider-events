# Upgrading

The initial PHP API targets v1. Preserve named arguments, defaults and stored identifiers across compatible releases. Storage format 1 uses Laravel encrypted JSON containing event ID, kind, activity ID, UTC occurrence, schema version and canonical facts. Identity and fingerprint use separate v1 SHA-256 encodings. Keep old readers and comparison formats available after payload expiry. Never recompute retained keys without a migration preserving deduplication.

Before changing adapters, replay historical requests in both directions. Select normalization by a verified schema marker or immutable occurrence cutoff. Without one, keep the prior shape for overlapping retries. Keep display enrichment outside facts. Support each saved version until work drains. An unsupported version is held. Review divergent evidence explicitly.

For key rotation, set the new Laravel `APP_KEY` and keep the old key in `APP_PREVIOUS_KEYS`. Rebuild cached configuration and restart workers. Keep previous keys until all retained event and conflict payloads have expired or been securely re-encrypted, including indefinite holds. Verify old evidence is readable before resuming work. Rotation leaves lookup hashes unchanged.

The v1 source layout groups public classes by role. Their namespaces and the serialized queue job name are unchanged. If you use a local path repository, regenerate Composer’s autoloader after pulling the reorganization and restart long-running workers. No schema or evidence migration is required.
