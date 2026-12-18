<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Persistence;

/** Typed projection of the selected database columns. */
final class Record
{
    public private(set) string $id;

    public private(set) string $integration;

    public private(set) string $status;

    public private(set) string $event_key;

    public private(set) ?string $activity_key = null;

    public private(set) string $kind;

    public private(set) ?int $occurred_at = null;

    public private(set) string $fingerprint;

    public private(set) string $original_digest;

    public private(set) string $provider_event_id;

    public private(set) string $channel;

    public private(set) string $disposition;

    public private(set) int $received_at;

    public private(set) int $attempts;

    public private(set) int $cycle_attempts;

    public private(set) int $revision;

    public private(set) int $storage_version;

    public private(set) int $version;

    public private(set) int $original_version;

    public private(set) ?string $tenant = null;

    public private(set) ?string $account = null;

    public private(set) ?string $payload = null;

    public private(set) ?string $original_payload = null;

    public private(set) ?string $decision = null;

    public private(set) ?string $reason = null;

    public private(set) ?string $lease_token = null;

    public private(set) ?string $reference = null;

    public private(set) ?string $dismissal_reason = null;

    public private(set) ?string $conflict_status = null;

    public private(set) ?string $resolution_reason = null;

    public private(set) ?int $available_at = null;

    public private(set) ?int $recover_at = null;

    public private(set) ?int $completed_at = null;

    public private(set) ?int $dismissed_at = null;

    public private(set) ?int $payload_expires_at = null;

    public private(set) ?int $acknowledged_at = null;

    public private(set) ?int $resolved_at = null;

    public private(set) ?int $lease_expires_at = null;

    public function __construct(\stdClass $row)
    {
        foreach (get_object_vars($row) as $field => $value) {
            if (property_exists($this, $field)) {
                if (is_string($value) && (str_ends_with($field, '_at') || in_array($field, [
                    'attempts', 'cycle_attempts', 'revision', 'version', 'storage_version', 'original_version',
                ], true))) {
                    $integer = (int) $value;
                    if ((string) $integer !== $value) {
                        throw new \UnexpectedValueException('Invalid database integer for '.$field);
                    }
                    $value = $integer;
                }
                $this->{$field} = $value;
            }
        }
    }

    public static function from(?\stdClass $row): ?self
    {
        return $row instanceof \stdClass ? new self($row) : null;
    }
}
