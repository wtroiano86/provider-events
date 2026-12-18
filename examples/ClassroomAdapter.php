<?php

declare(strict_types=1);

namespace App;

use WTroiano\ProviderEvents\AdapterRequest;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Inbound;
use WTroiano\ProviderEvents\ProviderEvent;

final class ClassroomAdapter implements Adapter
{
    public function parse(AdapterRequest $input): Inbound
    {
        $request = $input->request;
        $body = $request->getContent();
        $secret = config()->string('services.classroom.secret');
        $sent = $request->header('X-Sent-At', '');
        if ($secret === '' || ! ctype_digit($sent) || abs(time() - (int) $sent) > 300
            || ! hash_equals(hash_hmac('sha256', $sent.'.'.$body, $secret), $request->header('X-Signature', ''))) {
            return Inbound::forbidden('invalid_signature');
        }

        $data = json_decode($body, true, 8);
        foreach (['checkin', 'enrollment', 'session'] as $field) {
            if (! is_string($data[$field] ?? null) || ! preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $data[$field])) {
                return Inbound::rejected('invalid_payload');
            }
        }

        return Inbound::event(new ProviderEvent(
            eventId: $data['checkin'],
            kind: 'attendance.recorded',
            activityId: $data['enrollment'],
            facts: ['session' => $data['session']],
        ));
    }
}
