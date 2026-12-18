<?php

declare(strict_types=1);

return [
    'connection' => null, 'queue' => ['connection' => null, 'name' => null],
    'processing' => ['max_attempts' => 5, 'backoff' => [10, 60, 300, 900], 'lease' => 120, 'dispatch_grace' => 60],
    'operations' => ['batch_size' => 100],
    'retention' => ['payload_days' => 30, 'receipt_days' => 30, 'identity_days' => 365],
    'limits' => ['payload_bytes' => 65536, 'facts_depth' => 16],
];
