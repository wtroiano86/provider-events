<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use WTroiano\ProviderEvents as P;

require __DIR__.'/bootstrap-consumer.php';

$scope = new P\Scope(account: 'east');
$events = app(P\Events::class);
$receipts = app(P\Receipts::class);
$row = DB::table('provider_events')->sole();
$action = $argv[1];

if ($action === 'overdue') {
    if ($row->status !== 'pending' || DB::table('jobs')->count() !== 1) {
        throw new RuntimeException('Expected exactly one queued original');
    }
    DB::table('provider_events')->where('id', $row->id)->update(['recover_at' => 1]);
    exit;
}

if ($action === 'reserved') {
    if (DB::table('jobs')->count() !== 2 || $row->attempts !== 0) {
        throw new RuntimeException('Overlapping recovery must create exactly one extra job');
    }
    exit;
}

if ($action === 'conflict') {
    $body = '{"checkin":"781","enrollment":"54","session":"lesson-8"}';
    $sent = (string) time();
    $request = Request::create('/attendance', 'POST', content: $body);
    $request->headers->set('X-Sent-At', $sent);
    $request->headers->set('X-Signature', hash_hmac('sha256', $sent.'.'.$body, 'test-only'));
    if (app(P\Receiver::class)->callback(new P\ReceiveRequest($request, 'classroom', $scope))->getStatusCode() !== 409
        || $events->find(new P\EventLookup('classroom', $row->id, new P\Scope(account: 'East'))) !== null) {
        throw new RuntimeException('Conflict or exact scope failed');
    }
    $allowed = [new P\StatusQuery('classroom', $scope), new P\StatusQuery('classroom')];
    $page = $events->search(new P\EventSearch($allowed, externalId: '781', activityId: '54', kind: 'attendance.recorded', hasConflicts: true));
    $detail = $events->details(new P\EventLookup('classroom', $row->id, $scope));
    if (count($page->items) !== 1 || $page->items[0]->summary->id !== $row->id
        || $detail?->event->summary->status !== P\Status::Completed || $detail->technicalRetryEligible
        || $events->search(new P\EventSearch($allowed, kind: 'Attendance.recorded'))->items !== []) {
        throw new RuntimeException('Scoped event search or details failed');
    }
    DB::table('provider_events')->where('id', $row->id)->update(['payload_expires_at' => 1]);
    exit;
}

if (in_array($action, ['ack', 'resolve', 'prune'], true)) {
    touch($action.'.ready');
    foreach (['ack', 'resolve', 'prune'] as $peer) {
        waitForConsumerSignal($peer.'.ready');
    }
}

if ($action === 'prune') {
    exit(Artisan::call('provider-events:prune --execute'));
}

if (in_array($action, ['ack', 'resolve'], true)) {
    $id = DB::table('provider_event_receipts')->where('disposition', 'conflict')->orderBy('id')->first()->id;
    $result = $action === 'ack'
        ? $receipts->acknowledgeConflict(new P\ReceiptLookup('classroom', $id, $scope))
        : $receipts->resolveConflict(new P\ResolveConflict('classroom', $id, $scope, 'reviewed'));
    if ($result->outcome !== P\MutationOutcome::Changed && ($action !== 'ack' || $result->outcome !== P\MutationOutcome::Ineligible)) {
        throw new RuntimeException('Conflict transition failed');
    }
    exit;
}

if ($action === 'prepare-hold') {
    $open = $receipts->openConflicts(new P\ReviewQuery('classroom', $scope))->items;
    $closed = DB::table('provider_event_receipts')->where('conflict_status', 'resolved')->sole();
    if ($row->payload === null || count($open) !== 1 || $closed->resolution_reason !== 'reviewed'
        || $closed->expires_at <= $closed->resolved_at || $open[0]->conflictStatus !== P\ConflictStatus::Unresolved
        || $receipts->resolveConflict(new P\ResolveConflict('classroom', $open[0]->id, $scope))->outcome !== P\MutationOutcome::Changed) {
        throw new RuntimeException('Evidence protection or conflict resolution failed');
    }
    // Seed a held revision retaining a previous host effect, as after a crash.
    DB::table('provider_events')->where('id', $row->id)->update([
        'status' => 'held', 'decision' => 'held', 'reason' => 'review', 'reference' => null, 'revision' => 3,
        'completed_at' => null, 'payload_expires_at' => null, 'expires_at' => null,
    ]);
    exit;
}

if ($action === 'resume' || $action === 'dismiss') {
    $result = $action === 'resume'
        ? $events->resume(new P\ResumeEvent('classroom', $row->id, 3, $scope))
        : $events->dismiss(new P\DismissEvent('classroom', $row->id, 3, 'retired', $scope));
    file_put_contents($action.'.result', $result->outcome->value);
    exit;
}

if ($action === 'verify') {
    $outcomes = [file_get_contents('resume.result'), file_get_contents('dismiss.result')];
    sort($outcomes);
    if ($outcomes !== ['changed', 'stale'] || DB::table('attendance')->count() !== 1
        || ! in_array($row->status, ['dismissed', 'completed'], true)) {
        throw new RuntimeException('Competing hold mutations did not serialize');
    }
    Carbon::setTestNow(now()->addDays(401));
    for ($i = 0; $i < 3; $i++) {
        if (Artisan::call('provider-events:prune --execute') !== 0) {
            throw new RuntimeException('Pruning failed');
        }
    }
    if (DB::table('provider_events')->exists() || DB::table('provider_event_receipts')->exists()) {
        throw new RuntimeException('Retention did not clear terminal history');
    }
    echo "Review race and retention verified\n";
    exit;
}

throw new InvalidArgumentException;
