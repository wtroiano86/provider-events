<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Application;
use WTroiano\ProviderEvents\ProviderEventsServiceProvider;

abstract class TestCase extends \Orchestra\Testbench\TestCase
{
    /** @param Application $app
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [ProviderEventsServiceProvider::class];
    }

    /** @param Application $app */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', str_repeat('k', 32));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('queue.default', 'sync');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
