<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use WTroiano\ProviderEvents as P;

require __DIR__.'/bootstrap-consumer.php';

[, $scenario, $role] = $argv;
$key = 'race-'.$scenario;
if (DB::getDriverName() === 'sqlite') {
    DB::statement('PRAGMA busy_timeout = 5000');
}
config(['provider-events.queue.name' => $key, 'provider-events.processing.lease' => 1]);
$events = DB::table('provider_events')->where('integration', $key);
$jobs = DB::table('jobs')->where('queue', $key);
$fixture = new class implements P\Contracts\Adapter, P\Contracts\Handler
{
    public int $calls = 0;

    public function parse(P\AdapterRequest $input): P\Inbound
    {
        return P\Inbound::event(new P\ProviderEvent('same-id', 'sample', facts: ['value' => $input->request->getContent()]));
    }

    public function handle(P\Delivery $delivery): P\Decision
    {
        $this->calls++;
        if ($delivery->integration === 'race-resume' && $delivery->attempt === 1) {
            return P\Decision::held('review');
        }
        if ($delivery->integration === 'race-late') {
            touch('late.claimed');
            waitForConsumerSignal('late.recovering');
            DB::connection()->beforeExecuting(static function (): void {
                touch('late.finishing');
            });
        }

        return P\Decision::applied('effect');
    }
};
app()->instance($fixture::class, $fixture);
$mode = $scenario === 'reservation' ? P\Mode::Queued : P\Mode::Immediate;
app(P\Registry::class)->register(new P\Integration($key, $fixture::class, $fixture::class, $mode));
$send = static fn (string $value): int => app(P\Receiver::class)->callback(new P\ReceiveRequest(Request::create('/', 'POST', content: $value), $key))->getStatusCode();

function runRaceCommand(string $command, string $expected): void
{
    if (Artisan::call('provider-events:'.$command) !== 0 || ! str_contains(Artisan::output(), $expected)) {
        throw new RuntimeException($command.' failed: '.Artisan::output());
    }
}

if (in_array($scenario, ['review', 'resume'], true)) {
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $receipts = app(P\Receipts::class);
    $service = app(P\Events::class);
    $filter = new P\ReviewQuery($key);
    if ($role === 'peer') {
        waitForConsumerSignal($scenario.'.locked');
        DB::connection()->beforeExecuting(static function (string $sql) use ($scenario): void {
            if (str_contains($sql, 'for update') || str_starts_with($sql, 'update ')) {
                touch($scenario.'.waiting');
            }
        });
        if ($scenario === 'resume') {
            config(['provider-events.processing.dispatch_grace' => 1]);
            $held = $service->held($filter)->items[0];
            $result = $service->resume(new P\ResumeEvent($key, $held->id, $held->revision));
            if ($result->outcome !== P\MutationOutcome::Changed || (int) $events->sole()->available_at < (int) file_get_contents('resume.release')) {
                throw new RuntimeException('Resume used a timestamp from before write access');
            }
            runRaceCommand('recover', 'changed=0');
            if ($jobs->count() !== 1) {
                throw new RuntimeException('Expected one resumed job');
            }
            Artisan::call('queue:work database --once --queue='.$key.' --tries=1');
            if ($service->find(new P\EventLookup($key, $held->id))->status !== P\Status::Completed) {
                throw new RuntimeException('Resumed worker did not complete');
            }
        } else {
            $id = $receipts->openConflicts($filter)->items[0]->id;
            $result = $receipts->resolveConflict(new P\ResolveConflict($key, $id));
            $row = DB::table('provider_event_receipts')->where('id', $id)->sole();
            if ($result->outcome !== P\MutationOutcome::Changed || $row->acknowledged_at === null
                || $row->resolved_at < $row->acknowledged_at || $row->resolved_at < file_get_contents('review.release')
                || $row->expires_at - $row->resolved_at !== 30 * 86400000000) {
                throw new RuntimeException('Resolution did not use the post-lock review time');
            }
        }
        touch($scenario.'.finished');
        exit;
    }

    if ($send('first') !== 200 || $send('first') !== 200 || $fixture->calls !== 1) {
        throw new RuntimeException('Stringified delivery or duplicate failed');
    }
    $pause = static function () use ($scenario): void {
        touch($scenario.'.locked');
        waitForConsumerSignal($scenario.'.waiting');
        usleep(1300000);
        file_put_contents($scenario.'.release', (string) (int) (microtime(true) * 1000000));
    };
    if ($scenario === 'resume') {
        DB::transaction(static function () use ($events, $pause): void {
            $events->update(['reason' => 'review']);
            $pause();
        });
    } else {
        if ($send('other') !== 409) {
            throw new RuntimeException('Expected conflict');
        }
        $id = $receipts->openConflicts($filter)->items[0]->id;
        DB::listen(static function (QueryExecuted $query) use ($pause): void {
            if (str_starts_with($query->sql, 'update ') && str_contains($query->sql, 'acknowledged_at')) {
                $pause();
            }
        });
        if ($receipts->acknowledgeConflict(new P\ReceiptLookup($key, $id))->outcome !== P\MutationOutcome::Changed) {
            throw new RuntimeException('Acknowledgement failed');
        }
    }
    waitForConsumerSignal($scenario.'.finished');
    echo "Concurrent $scenario with stringified fetches verified\n";
    exit;
}

if ($role === 'peer') {
    if ($scenario === 'late') {
        waitForConsumerSignal('late.claimed');
        usleep(1200000);
        // Keep recovery uncommitted until the original worker attempts to finish.
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'update ') && str_contains($query->sql, 'lease_token')) {
                touch('late.recovering');
                waitForConsumerSignal('late.finishing');
            }
        });
        runRaceCommand('recover', 'changed=1');
    } elseif ($scenario === 'reservation') {
        waitForConsumerSignal('reservation.locked');
        config(['provider-events.processing.dispatch_grace' => 1]);
        DB::connection()->beforeExecuting(static function (string $sql): void {
            if (str_contains($sql, 'for update') || str_starts_with($sql, 'update ')) {
                touch('reservation.waiting');
            }
        });
        runRaceCommand('recover', 'changed=1');
        runRaceCommand('recover', 'changed=0');
        if ($jobs->count() !== 2 || $events->sole()->attempts !== 0) {
            throw new RuntimeException('Expected only the original job and one reservation');
        }
    } elseif ($scenario === 'conflict') {
        waitForConsumerSignal('conflict.locked');
        DB::listen(static function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'payload_expires_at') && str_contains($query->sql, 'order by')) {
                touch('conflict.selected');
            }
        });
        runRaceCommand('prune --execute', 'payload examined=1 changed=0 skipped=1');
    } elseif ($scenario === 'identity') {
        waitForConsumerSignal('identity.eligible');
        DB::listen(static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'delete from') && str_contains($query->sql, 'provider_events')) {
                touch('identity.deleting');
                waitForConsumerSignal('identity.inserting');
            }
        });
        runRaceCommand('prune --execute', 'identity examined=1 changed=1');
    }
    touch($scenario.'.finished');
    exit;
}

if ($send('first') !== 200) {
    throw new RuntimeException('Original delivery failed');
}
if ($scenario === 'late') {
    waitForConsumerSignal('late.finished');
    $row = $events->sole();
    if ($row->status !== 'pending' || $row->reason !== 'lease_expired' || $row->attempts !== 1 || $row->revision !== 2
        || $row->reference !== null || $row->decision !== null || $jobs->count() !== 1) {
        throw new RuntimeException('Late decision overwrote recovery');
    }
} elseif ($scenario === 'reservation') {
    $events->update(['recover_at' => 1]);
    DB::transaction(static function () use ($events): void {
        $events->update(['reason' => null]);
        touch('reservation.locked');
        waitForConsumerSignal('reservation.waiting');
        usleep(1500000);
    });
    waitForConsumerSignal('reservation.finished');
} elseif ($scenario === 'conflict') {
    $events->update(['payload_expires_at' => 1]);
    // Hold the parent while the pruner selects its still-visible payload.
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'select *') && str_contains($query->sql, 'event_key')) {
            touch('conflict.locked');
            waitForConsumerSignal('conflict.selected');
        }
    });
    if ($send('changed') !== 409) {
        throw new RuntimeException('Conflict was not accepted for review');
    }
    waitForConsumerSignal('conflict.finished');
    $row = $events->sole();
    $conflict = DB::table('provider_event_receipts')->where('provider_event_id', $row->id)->where('disposition', 'conflict')->sole();
    if ($row->payload === null || $conflict->payload === null || $conflict->conflict_status !== 'unresolved' || $fixture->calls !== 1) {
        throw new RuntimeException('Concurrent pruning lost protected evidence');
    }
} elseif ($scenario === 'identity') {
    $original = (clone $events)->sole();
    $events->update(['expires_at' => 1, 'payload_expires_at' => 1]);
    DB::table('provider_event_receipts')->where('provider_event_id', $original->id)->update(['expires_at' => 1]);
    runRaceCommand('prune --execute', 'receipt examined=1 changed=1');
    touch('identity.eligible');
    waitForConsumerSignal('identity.deleting');
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_starts_with($sql, 'insert into')) {
            touch('identity.inserting');
        }
    });
    if ($send('first') !== 200) {
        throw new RuntimeException('Redelivery failed during identity deletion');
    }
    waitForConsumerSignal('identity.finished');
    $new = $events->sole();
    $receipt = DB::table('provider_event_receipts')->where('provider_event_id', $new->id)->sole();
    if ($new->id === $original->id || $new->event_key !== $original->event_key || $new->status !== 'completed'
        || $receipt->disposition !== 'original' || $fixture->calls !== 2) {
        throw new RuntimeException('Redelivery did not establish a new identity');
    }
}
echo "Concurrent $scenario verified\n";
