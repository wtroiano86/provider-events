<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use WTroiano\ProviderEvents as P;

require __DIR__.'/bootstrap-consumer.php';

if (DB::getDriverName() === 'sqlite') {
    DB::statement('PRAGMA busy_timeout = 5000');
}
$key = $argv[1] === 'stall' ? 'stall-probe' : 'lease-probe';
$events = DB::table('provider_events')->where('integration', $key);
if ($argv[1] === 'lock') {
    waitForConsumerSignal('handler.ready');
    DB::transaction(function () use ($events): void {
        $events->update(['reason' => null]);
        $expires = $events->sole()->lease_expires_at;
        touch('lock.ready');
        waitForConsumerSignal('decision.ready');
        $remaining = $expires - (int) (microtime(true) * 1000000);
        if ($remaining <= 0) {
            throw new RuntimeException('Lease expired before the worker could contend for the lock');
        }
        usleep($remaining + 300000);
    });
    exit;
}

$fixture = new class implements P\Contracts\Adapter, P\Contracts\Handler
{
    public function parse(P\AdapterRequest $input): P\Inbound
    {
        return P\Inbound::event(new P\ProviderEvent('sample', 'test'));
    }

    public function handle(P\Delivery $delivery): P\Decision
    {
        if ($delivery->integration === 'stall-probe') {
            DB::connection()->beforeExecuting(static function (string $sql): void {
                if (str_starts_with($sql, 'update ') && str_contains($sql, 'lease_token') && str_contains($sql, 'completed_at')) {
                    usleep(1300000);
                }
            });

            return P\Decision::applied('stalled-write');
        }
        touch('handler.ready');
        waitForConsumerSignal('lock.ready');
        touch('decision.ready');

        return P\Decision::applied('late-write');
    }
};
config(['provider-events.processing.lease' => 1]);
app()->instance($fixture::class, $fixture);
app(P\Registry::class)->register(new P\Integration($key, $fixture::class, $fixture::class, P\Mode::Immediate));
app(P\Receiver::class)->callback(new P\ReceiveRequest(Request::create('/'), $key));
$row = $events->sole();
if ($row->status !== 'processing' || $row->reference !== null || $row->lease_expires_at > microtime(true) * 1000000) {
    throw new RuntimeException('Worker failed to discard the decision after waiting for the lock');
}
if (Artisan::call('provider-events:recover') !== 0 || $events->sole()->status !== 'pending' || $events->sole()->reason !== 'lease_expired') {
    throw new RuntimeException('Expired attempt was not recovered');
}
echo "Lease expiry for $key verified\n";
