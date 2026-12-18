<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use WTroiano\ProviderEvents as P;

require __DIR__.'/bootstrap-consumer.php';

if ($argv[1] === 'accept') {
    // End this process after the acceptance transaction but before dispatch.
    Event::listen(P\Events\ProviderEventAccepted::class, static function (): never {
        exit(71);
    });
    $body = '{"checkin":"interrupted","enrollment":"55","session":"lesson-9"}';
    $sent = (string) time();
    $request = Request::create('/attendance', 'POST', content: $body);
    $request->headers->set('X-Sent-At', $sent);
    $request->headers->set('X-Signature', hash_hmac('sha256', $sent.'.'.$body, 'test-only'));
    app(P\Receiver::class)->callback(new P\ReceiveRequest($request, 'classroom'));
    throw new RuntimeException('Missed the pre-dispatch interruption');
}

$row = DB::table('provider_events')->sole();
$effects = DB::table('attendance')->where('delivery_key', $row->event_key);
if ($argv[1] === 'work') {
    if ($row->status !== 'pending' || $row->attempts !== 0 || DB::table('jobs')->exists() || $effects->exists()) {
        throw new RuntimeException('Expected durable acceptance without a job');
    }
    Carbon::setTestNow(now()->addSeconds(61));
    if (Artisan::call('provider-events:recover') !== 0 || DB::table('jobs')->count() !== 1) {
        throw new RuntimeException('Lost dispatch was not recovered');
    }
    // Stop the real worker as soon as the host write has autocommitted.
    DB::listen(static function (QueryExecuted $query): void {
        if (str_starts_with(strtolower($query->sql), 'insert') && str_contains($query->sql, 'attendance') && $query->connection->transactionLevel() === 0) {
            exit(72);
        }
    });
    Artisan::call('queue:work database --once --tries=3');
    throw new RuntimeException('Missed the post-commit interruption');
}

if ($row->status !== 'processing' || $row->attempts !== 1 || $effects->count() !== 1) {
    throw new RuntimeException('Expected a committed host effect and an unfinished claim');
}
$reference = (string) $effects->sole()->id;
Carbon::setTestNow(now()->addSeconds(200));
if (Artisan::call('provider-events:recover') !== 0 || DB::table('provider_events')->sole()->reason !== 'lease_expired') {
    throw new RuntimeException('Worker interruption was not recovered');
}
Carbon::setTestNow(now()->addSeconds(11));
$exit = Artisan::call('queue:work database --stop-when-empty --sleep=0 --tries=3');
$final = DB::table('provider_events')->sole();
if ($exit !== 0 || $final->status !== 'completed' || $final->attempts !== 2 || $final->reference !== $reference
    || $effects->count() !== 1 || DB::table('provider_event_receipts')->count() !== 1 || DB::table('jobs')->exists() || DB::table('failed_jobs')->exists()) {
    throw new RuntimeException('Replay did not converge on the original host effect');
}
echo "Recovery before dispatch and after host commit verified\n";
