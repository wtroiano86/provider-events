<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use WTroiano\ProviderEvents\Receiver;
use WTroiano\ProviderEvents\ReceiveRequest;
use WTroiano\ProviderEvents\Scope;

require __DIR__.'/bootstrap-consumer.php';
if (! str_contains(new ReflectionClass(Receiver::class)->getFileName(), '/vendor/wtroiano/provider-events/')) {
    throw new RuntimeException('Wrong source');
}
if ($argv[1] === 'verify') {
    if (DB::table('provider_events')->sole()->attempts !== 1 || DB::table('attendance')->count() !== 1 || DB::table('provider_events')->sole()->status !== 'completed' || DB::table('provider_event_receipts')->where('disposition', 'original')->count() !== 1 || DB::table('provider_event_receipts')->count() !== (int) $argv[2]) {
        throw new RuntimeException('Incorrect delivery totals');
    }
    echo app()->version().' '.DB::connection()->getDriverName().' '.DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION)." verified\n";
    exit;
}
$body = '{"checkin":"781","enrollment":"54","session":"lesson-7"}';
$sent = (string) time();
$request = Request::create('/attendance', 'POST', content: $body);
$request->headers->set('X-Sent-At', $sent);
$request->headers->set('X-Signature', hash_hmac('sha256', $sent.'.'.$body, 'test-only'));
$response = app(Receiver::class)->callback(new ReceiveRequest($request, 'classroom', new Scope(account: 'east')));
if ($response->getStatusCode() !== 200 || DB::table('provider_events')->sole()->account !== 'east') {
    throw new RuntimeException('Acceptance failed');
}
