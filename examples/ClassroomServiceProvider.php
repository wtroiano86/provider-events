<?php

declare(strict_types=1);

namespace App;

use Illuminate\Support\ServiceProvider;
use WTroiano\ProviderEvents\Integration;
use WTroiano\ProviderEvents\Registry;

final class ClassroomServiceProvider extends ServiceProvider
{
    public function boot(Registry $registry): void
    {
        $registry->register(new Integration(
            key: 'classroom',
            adapter: ClassroomAdapter::class,
            handler: RecordAttendance::class,
        ));
    }
}
