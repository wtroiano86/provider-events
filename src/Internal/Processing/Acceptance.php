<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Processing;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use WTroiano\ProviderEvents\Context;
use WTroiano\ProviderEvents\DecisionType;
use WTroiano\ProviderEvents\Events\ProviderEventAccepted;
use WTroiano\ProviderEvents\Events\ProviderEventConflictDetected;
use WTroiano\ProviderEvents\Events\ProviderEventHeld;
use WTroiano\ProviderEvents\Integration;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Support\Time;
use WTroiano\ProviderEvents\Mode;
use WTroiano\ProviderEvents\Outcome;
use WTroiano\ProviderEvents\ProviderEvent;
use WTroiano\ProviderEvents\Result;
use WTroiano\ProviderEvents\Status;

final readonly class Acceptance
{
    public function __construct(private Store $store, private Processor $processor) {}

    public function accept(Context $context, Integration $integration, ProviderEvent $event): Result
    {
        $this->store->guard();
        try {
            $json = Codec::encode($event);
        } catch (\InvalidArgumentException|\JsonException) {
            return new Result($context, Outcome::Rejected, reason: 'invalid_payload');
        }
        $scope = $context->scope;
        $key = Codec::key($integration->key, $scope, 'event', $event->eventId);
        $id = (string) Str::ulid();
        $receipt = (string) Str::ulid();
        $now = Time::now();
        $held = ! in_array($event->version, $integration->supportedVersions, true);
        $reason = $held ? 'unsupported_version' : null;
        $schedule = $held ? null : Time::schedule($now);
        $original = [
            'id' => $id,
            'integration' => $integration->key,
            'tenant' => $scope->tenant,
            'account' => $scope->account,
            'scope_key' => Codec::key($integration->key, $scope),
            'event_key' => $key,
            'activity_key' => $event->activityId === null ? null : Codec::key($integration->key, $scope, 'activity', $event->activityId),
            'received_at' => $now,
            'occurred_at' => $event->occurredAt instanceof \DateTimeImmutable ? Time::micros($event->occurredAt) : null,
            'kind' => $event->kind,
            'version' => $event->version,
            'storage_version' => 1,
            'status' => $held ? 'held' : 'pending',
            'reason' => $reason,
            'payload' => Crypt::encryptString($json),
            'fingerprint' => Codec::fingerprint($json, 1),
        ] + ($schedule ?? []);
        $base = [
            'id' => $receipt,
            'received_at' => $now,
            'channel' => $context->channel->value,
            'version' => $event->version,
        ];
        // PostgreSQL aborts the transaction on uniqueness failure. Lock the
        // winner in a new transaction and retry if pruning won the gap.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            try {
                $this->store->db->transaction(function () use ($original, $base, $id, $now): void {
                    $this->store->insertOne($this->store->events(), $original);
                    $this->store->insertOne($this->store->receipts(), $base + [
                        'provider_event_id' => $id,
                        'fingerprint' => $original['fingerprint'],
                        'disposition' => 'original',
                        'expires_at' => Time::expiry($now, 'receipt'),
                    ]);
                }, 3);
                break;
            } catch (UniqueConstraintViolationException $error) {
                if (! str_contains($error->getPrevious()?->getMessage() ?? '', 'event_key')) {
                    throw $error;
                }
                $existing = $this->store->db->transaction(function () use ($key, $base, $json, $original, $now): ?Record {
                    $row = Record::from($this->store->eventsForUpdate()->where('event_key', $key)->first());
                    if (! $row instanceof Record) {
                        return null;
                    }
                    $digest = Codec::fingerprint($json, $row->storage_version);
                    $conflict = $digest !== $row->fingerprint;
                    $this->store->insertOne($this->store->receipts(), $base + [
                        'provider_event_id' => $row->id,
                        'fingerprint' => $digest,
                        'disposition' => $conflict ? 'conflict' : 'duplicate',
                    ] + ($conflict ? [
                        'payload' => $original['payload'],
                        'conflict_status' => 'unresolved',
                        'reason' => 'evidence_mismatch',
                    ] : ['expires_at' => Time::expiry($now, 'receipt')]));

                    return $row;
                }, 3);
                if (! $existing) {
                    if ($attempt === 3) {
                        throw $error;
                    }

                    continue;
                }
                if ($existing->fingerprint !== Codec::fingerprint($json, $existing->storage_version)) {
                    Store::emit(new ProviderEventConflictDetected(
                        $existing->id,
                        $integration->key,
                        $existing->revision,
                        $existing->attempts,
                        Time::date($now),
                        $receipt,
                        'evidence_mismatch',
                    ));

                    return new Result($context, Outcome::Conflict, $receipt, reason: 'evidence_mismatch');
                }

                return $this->result($context, Outcome::Duplicate, $receipt, $existing);
            }
        }
        Store::emit(new ProviderEventAccepted($id, $integration->key, 0, 0, Time::date($now), $receipt));
        $committed = null;
        try {
            if ($schedule === null) {
                Store::emit(new ProviderEventHeld($id, $integration->key, 0, 0, Time::date($now), null, $reason));
            } elseif ($context->mode === Mode::Immediate) {
                $committed = $this->processor->run($id);
            } else {
                $this->processor->dispatchReserved($id, $schedule['recover_at']);
            }
            $row = Record::from($this->store->events()->where('id', $id)->first());
            if ($row instanceof Record) {
                return $this->result($context, Outcome::Accepted, $receipt, $row);
            }
        } catch (\Throwable) {
            Store::warn('post_commit');
        }
        if ($committed instanceof Record) {
            return $this->result($context, Outcome::Accepted, $receipt, $committed);
        }

        return new Result(
            $context,
            Outcome::Accepted,
            $receipt,
            $id,
            $reason,
            status: $held ? Status::Held : null,
        );
    }

    private function result(Context $context, Outcome $outcome, string $receipt, Record $row): Result
    {
        return new Result(
            $context,
            $outcome,
            $receipt,
            $row->id,
            $row->status === 'dismissed' ? null : $row->reason,
            $row->reference,
            Status::from($row->status),
            $row->decision === null ? null : DecisionType::from($row->decision),
        );
    }
}
