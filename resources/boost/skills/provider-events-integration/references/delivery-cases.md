# Delivery cases

Keep these fixtures synthetic. Generate a fresh valid signature for each mutated body unless the case explicitly tests signature failure.

| Change | Expected behavior |
| --- | --- |
| Original verified event | Empty 200 by default, one original receipt and one logical event |
| Same evidence with reordered map keys | Duplicate receipt, no additional handler delivery |
| Changed fact, activity, kind, list order or occurrence instant on the same identity | 409, protected conflict, original remains authoritative |
| Schema version alone changes on redelivery | Duplicate, original version retained |
| Unsupported version on a new identity | Accepted and held without executing the handler |
| Same external ID in another authorized scope | Independent event |
| Tampered bytes or expired signature | Forbidden by the adapter, no receipt |
| Unsigned browser state or wrong session | Denied before navigation or event acceptance |
| Host effect commits before a crash | Retry returns the existing reference with one durable effect |

For a schema change, replay historical deliveries through both adapter versions. Preserve the old normalized shape for overlapping retries. Use a verified discriminator for new shapes. A version bump alone cannot suppress a conflict. Keep display enrichment outside facts.
