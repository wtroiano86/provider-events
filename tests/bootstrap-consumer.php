<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Let uncaught assertions terminate the smoke process with a non-zero exit code.
restore_exception_handler();

function waitForConsumerSignal(string $file): void
{
    for ($i = 0; $i < 1000; $i++) {
        if (is_file($file)) {
            return;
        }
        usleep(10000);
    }
    throw new RuntimeException('Missing signal '.$file);
}
