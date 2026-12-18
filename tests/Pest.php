<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Fixtures\Classroom;
use Tests\TestCase;
use WTroiano\ProviderEvents as P;
use WTroiano\ProviderEvents\Scope;

pest()->extend(TestCase::class)->in('Feature');

function attendance(array $facts = ['session' => 'lesson-7'], int $version = 1, string $id = 'checkin-781'): P\Inbound
{
    return P\Inbound::event(new P\ProviderEvent(eventId: $id, kind: 'attendance.recorded', activityId: 'enrollment-54', occurredAt: new DateTimeImmutable('2026-12-01T09:30:00-05:00'), facts: $facts, version: $version));
}

function sendEvent(?P\Inbound $input = null, ?Scope $scope = null, bool $browser = false, string $key = 'classroom'): Response
{
    app(Classroom::class)->inbound = $input ?? attendance();
    $request = new P\ReceiveRequest(request: Request::create('/', 'POST', content: "signed\n"), integration: $key, scope: $scope);

    return $browser ? app(P\Receiver::class)->browserReturn($request) : app(P\Receiver::class)->callback($request);
}

function registerClassroom(): void
{
    app()->singleton(Classroom::class);
    app(P\Registry::class)->register(new P\Integration(key: 'classroom', adapter: Classroom::class, handler: Classroom::class, callback: P\Mode::Immediate, browserReturn: P\Mode::Queued));
}
