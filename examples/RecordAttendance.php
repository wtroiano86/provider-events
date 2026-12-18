<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\Facades\DB;
use WTroiano\ProviderEvents\Contracts\Handler;
use WTroiano\ProviderEvents\Decision;
use WTroiano\ProviderEvents\Delivery;

final class RecordAttendance implements Handler
{
    public function handle(Delivery $delivery): Decision
    {
        if ($delivery->event->kind !== 'attendance.recorded') {
            return Decision::ignored('unsupported_kind');
        }

        DB::table('attendance')->insertOrIgnore([
            'delivery_key' => $delivery->eventKey,
            'enrollment' => $delivery->event->activityId,
            'session' => $delivery->event->facts['session'],
        ]);
        $id = DB::table('attendance')->where('delivery_key', $delivery->eventKey)->sole()->id;

        return Decision::applied((string) $id);
    }
}
