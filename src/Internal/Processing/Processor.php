<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Processing;

use Illuminate\Container\Container;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Throwable;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\Handler;
use WTroiano\ProviderEvents\Decision;
use WTroiano\ProviderEvents\DecisionType;
use WTroiano\ProviderEvents\Delivery;
use WTroiano\ProviderEvents\Events\ProviderEventCompleted;
use WTroiano\ProviderEvents\Events\ProviderEventHeld;
use WTroiano\ProviderEvents\Events\ProviderEventProcessing;
use WTroiano\ProviderEvents\Events\ProviderEventRetryScheduled;
use WTroiano\ProviderEvents\Integration;
use WTroiano\ProviderEvents\Internal\Evidence\Codec;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\ProcessEvent;
use WTroiano\ProviderEvents\Internal\Support\Time;
use WTroiano\ProviderEvents\ProviderEvent;
use WTroiano\ProviderEvents\Registry;
use WTroiano\ProviderEvents\Scope;

final readonly class Processor
{
    public function __construct(private Store $store, private Registry $registry) {}

    public function dispatchReserved(
        string $id,
        ?int $reservedUntil,
        ?\DateTimeImmutable $availableAt = null,
        bool $recovery = false,
    ): bool {
        try {
            $name = Config::get('provider-events.queue.connection') === null ? null : Config::string('provider-events.queue.connection');
            $queue = Config::get('provider-events.queue.name') === null ? null : Config::string('provider-events.queue.name');
            $connection = $availableAt instanceof \DateTimeImmutable ? Queue::connection($name) : null;
            // Sync queues leave delayed work to recovery, even if a listener
            // ran past the grace period. Do not reserve a job we will skip.
            if ($connection instanceof SyncQueue) {
                return false;
            }
            if (! $this->ensureReservation($id, $reservedUntil)) {
                return false;
            }

            $connection ??= Queue::connection($name);
            if ($availableAt instanceof \DateTimeImmutable) {
                // Queue drivers store whole seconds. Never publish before eligibility.
                $second = $availableAt->getTimestamp() + (int) ($availableAt->format('u') !== '000000');
                $connection->later(\DateTimeImmutable::createFromTimestamp($second), new ProcessEvent($id), '', $queue);
            } else {
                $connection->push(new ProcessEvent($id), '', $queue);
            }

            return true;
        } catch (Throwable $throwable) {
            Store::warn('dispatch');
            if ($recovery) {
                throw $throwable;
            }

            return false;
        }
    }

    public function handler(Record $row): Handler|string
    {
        $integration = $this->registry->enabled($row->integration);
        if (! $integration instanceof Integration) {
            return 'integration_unavailable';
        }
        if (! in_array($row->version, $integration->supportedVersions, true)) {
            return 'unsupported_version';
        }
        try {
            if (! Container::getInstance()->make($integration->adapter) instanceof Adapter) {
                return 'adapter_unavailable';
            }
            $handler = Container::getInstance()->make($integration->handler);

            return $handler instanceof Handler ? $handler : 'handler_unavailable';
        } catch (Throwable) {
            return 'integration_unavailable';
        }
    }

    private function claim(string $id, string $token): ProviderEventProcessing|ProviderEventHeld|null
    {
        return $this->store->db->transaction(function () use ($id, $token): ProviderEventProcessing|ProviderEventHeld|null {
            $pending = $this->store->eventsForUpdate()->where('id', $id)->where('status', 'pending');
            $row = Record::from((clone $pending)->first(['integration', 'available_at', 'attempts', 'cycle_attempts', 'revision']));
            // Only time spent after obtaining write access counts toward the lease.
            $now = Time::now();
            if (! $row instanceof Record || $row->available_at === null || $row->available_at > $now) {
                return null;
            }

            $limit = Config::integer('provider-events.processing.max_attempts');
            $exhausted = $row->cycle_attempts >= $limit;
            $revision = $row->revision + 1;
            $values = [
                'revision' => $revision,
                'available_at' => null,
                'recover_at' => null,
            ] + ($exhausted ? [
                'status' => 'held',
                'reason' => 'attempts_exhausted',
            ] : [
                'status' => 'processing',
                'lease_token' => $token,
                'lease_expires_at' => $now + Config::integer('provider-events.processing.lease') * 1000000,
                'attempts' => $row->attempts + 1,
                'cycle_attempts' => $row->cycle_attempts + 1,
                'reason' => null,
            ]);
            $changed = $pending->where('revision', $row->revision)
                ->where('available_at', '<=', $now)
                ->where('cycle_attempts', $exhausted ? '>=' : '<', $limit)
                ->update($values);

            if ($changed !== 1) {
                return null;
            }

            return $exhausted
                ? new ProviderEventHeld($id, $row->integration, $revision, $row->attempts, Time::date($now), null, 'attempts_exhausted')
                : new ProviderEventProcessing($id, $row->integration, $revision, $row->attempts + 1, Time::date($now));
        }, 3);
    }

    public function run(string $id): ?Record
    {
        $this->store->guard();
        $token = bin2hex(random_bytes(16));
        $claim = $this->claim($id, $token);
        if ($claim === null) {
            return null;
        }
        Store::emit($claim);
        if ($claim instanceof ProviderEventHeld) {
            return null;
        }
        $row = Record::from($this->store->events()->where('lease_token', $token)->where('id', $id)->first());
        if (! $row instanceof Record) {
            return null;
        }
        $handler = $this->handler($row);
        $event = Codec::read($row);
        if (is_string($handler) || ! $event instanceof ProviderEvent) {
            return $this->finish($row, hold: is_string($handler) ? $handler : 'unreadable_evidence');
        }
        if ($row->lease_expires_at <= Time::now()) {
            return null;
        }
        try {
            $decision = $handler->handle(new Delivery(
                $id,
                $row->event_key,
                $event,
                $row->integration,
                new Scope($row->tenant, $row->account),
                $row->attempts,
                Time::date($row->received_at),
            ));
        } catch (Throwable) {
            return $this->finish($row);
        }

        return $this->finish($row, $decision);
    }

    private function finish(Record $row, ?Decision $decision = null, ?string $hold = null, bool $expired = false): ?Record
    {
        $this->store->guard();
        try {
            $transition = $this->store->db->transaction(function () use ($row, $decision, $hold, $expired): ?AttemptTransition {
                $query = $this->store->eventsForUpdate()->where('id', $row->id)
                    ->where('status', 'processing')
                    ->where('lease_token', $row->lease_token);

                // The lease can expire while waiting for the row lock.
                (clone $query)->first(['id']);
                $now = Time::now();
                $transition = $this->transition($row, $decision, $hold, $expired, $now);
                $changed = $query->where('lease_expires_at', $expired ? '<=' : '>', $now)
                    ->update($transition->values);

                // SQL and database hooks may stall after the predicate was bound.
                // A late write is still private to this transaction and must roll back.
                if ($changed === 1 && ! $expired && Time::now() >= $row->lease_expires_at) {
                    throw new LeaseExpired;
                }

                return $changed === 1 ? $transition : null;
            }, 3);
        } catch (LeaseExpired) {
            return null;
        }

        if ($transition === null) {
            return null;
        }

        $committed = new Record((object) (['id' => $row->id] + $transition->values));
        Store::emit($transition->notification);
        if ($transition->notification instanceof ProviderEventRetryScheduled) {
            $this->dispatchReserved($row->id, $committed->recover_at, $transition->notification->availableAt, recovery: $expired);
        }

        return $committed;
    }

    private function transition(Record $row, ?Decision $decision, ?string $hold, bool $expired, int $now): AttemptTransition
    {
        $revision = $row->revision + 1;
        $values = [
            'revision' => $revision,
            'lease_expires_at' => null,
            'lease_token' => null,
            'decision' => $decision?->type->value,
            'reference' => $decision?->reference,
            'reason' => $decision->reason ?? $hold,
        ];
        $args = [$row->id, $row->integration, $revision, $row->attempts, Time::date($now)];
        if ($decision instanceof Decision && $decision->type !== DecisionType::Held) {
            $values += ['status' => 'completed', 'completed_at' => $now] + Time::deadlines($now);
            $notification = new ProviderEventCompleted(...[...$args, $decision->type, $decision->reason]);
        } elseif ($hold !== null || $decision instanceof Decision || $row->cycle_attempts >= Config::integer('provider-events.processing.max_attempts')) {
            $values['status'] = 'held';
            $values['reason'] ??= 'attempts_exhausted';
            $notification = new ProviderEventHeld(...[...$args, $decision?->type, $values['reason']]);
        } else {
            $delays = Config::array('provider-events.processing.backoff');
            $delay = Config::integer('provider-events.processing.backoff.'.(min(count($delays), $row->cycle_attempts) - 1));
            $values += ['status' => 'pending'] + Time::schedule($now + $delay * 1000000);
            $values['reason'] = $expired ? 'lease_expired' : 'handler_failed';
            $notification = new ProviderEventRetryScheduled(...[...$args, $values['reason'], Time::date($values['available_at'])]);
        }

        return new AttemptTransition($values, $notification);
    }

    public function recover(string $id): bool
    {
        $this->store->guard();
        $row = Record::from($this->store->events()->where('id', $id)->first());
        if (! $row instanceof Record) {
            return false;
        }
        if ($row->status === 'processing') {
            return $this->finish($row, expired: true) instanceof Record;
        }

        return $this->dispatchReserved($id, null, recovery: true);
    }

    private function ensureReservation(string $id, ?int $reservedUntil): bool
    {
        if ($reservedUntil !== null && Time::now() < $reservedUntil) {
            return true;
        }

        // Renew only our own expired reservation. A listener may have run
        // recovery, and even the renewal itself can stall through commit.
        $this->store->guard();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reservedUntil = $this->reserve($id, $reservedUntil);
            if ($reservedUntil === null) {
                return false;
            }
            if (Time::now() < $reservedUntil) {
                return true;
            }
        }

        throw new \RuntimeException('Recovery reservation expired before dispatch');
    }

    private function reserve(string $id, ?int $expectedDeadline): ?int
    {
        return $this->store->db->transaction(function () use ($id, $expectedDeadline): ?int {
            $pending = $this->store->eventsForUpdate()->where('id', $id)->where('status', 'pending');
            if ($expectedDeadline !== null) {
                $pending->where('recover_at', $expectedDeadline);
            }
            (clone $pending)->first(['id']);
            $now = Time::now();
            $deadline = Time::schedule($now)['recover_at'];
            $changed = $pending->where('recover_at', '<=', $now)->update(['recover_at' => $deadline]);

            return $changed === 1 ? $deadline : null;
        }, 3);
    }
}
