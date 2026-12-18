<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WTroiano\ProviderEvents as P;

require __DIR__.'/bootstrap-consumer.php';

if (DB::getDriverName() === 'sqlite') {
    DB::statement('PRAGMA busy_timeout = 5000');
}
$events = DB::table('provider_events')->where('integration', 'claim-probe');
if ($argv[1] === 'lock') {
    waitForConsumerSignal('claim.accepted');
    DB::transaction(function () use ($events): void {
        $events->update(['reason' => null]);
        touch('claim.locked');
        waitForConsumerSignal('claim.started');
        usleep(1500000);
    });
    exit;
}

$fixture = new class implements P\Contracts\Adapter, P\Contracts\Handler
{
    public int $calls = 0;

    public function parse(P\AdapterRequest $input): P\Inbound
    {
        return P\Inbound::event(new P\ProviderEvent($input->request->getContent(), 'test'));
    }

    public function handle(P\Delivery $delivery): P\Decision
    {
        $this->calls++;

        return $delivery->integration === 'claim-probe'
            ? P\Decision::applied('handled')
            : P\Decision::held($this->calls === 1 ? 'Review' : 'review');
    }
};
app()->instance($fixture::class, $fixture);
$receiver = app(P\Receiver::class);
$key = $argv[1] === 'report' ? 'report-probe' : 'claim-probe';
app(P\Registry::class)->register(new P\Integration($key, $fixture::class, $fixture::class, P\Mode::Immediate));
if ($argv[1] === 'report') {
    foreach (['first', 'second'] as $id) {
        $receiver->callback(new P\ReceiveRequest(Request::create('/', 'POST', content: $id), $key));
    }
    $counts = app(P\Diagnostics::class)->status(new P\StatusQuery($key))->holdReasons;
    ksort($counts);
    if ($counts !== ['Review' => 1, 'review' => 1]) {
        throw new RuntimeException('Incorrect case-sensitive hold counts '.json_encode($counts));
    }
    echo "Case-sensitive hold counts verified\n";
    exit;
}

config(['provider-events.processing.lease' => 1, 'provider-events.processing.max_attempts' => 1]);
Event::listen(P\Events\ProviderEventAccepted::class, static function (): void {
    touch('claim.accepted');
    waitForConsumerSignal('claim.locked');
    DB::connection()->beforeExecuting(static function (): void {
        touch('claim.started');
    });
});
$receiver->callback(new P\ReceiveRequest(Request::create('/', 'POST', content: 'contended'), $key));
$row = $events->sole();
if ($row->status !== 'completed' || $row->attempts !== 1 || $fixture->calls !== 1 || $row->reference !== 'handled') {
    throw new RuntimeException("Claim after lock wait had status {$row->status}, {$row->attempts} attempts and {$fixture->calls} calls");
}
echo "Claim after lock contention verified\n";
