<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use WTroiano\ProviderEvents\Internal\Console\PruneCommand;
use WTroiano\ProviderEvents\Internal\Console\RecoverCommand;
use WTroiano\ProviderEvents\Internal\Console\StatusCommand;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Support\Time;

final class ProviderEventsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/provider-events.php', 'provider-events');
        $this->app->singleton(Registry::class);
        $this->app->bind(Store::class, static fn (): Store => new Store(DB::connection(Config::get('provider-events.connection') === null ? null : Config::string('provider-events.connection'))));
    }

    public function boot(): void
    {
        $defaults = require __DIR__.'/../../config/provider-events.php';
        $defaults = is_array($defaults) ? $defaults : throw new \LogicException;
        foreach (['processing', 'queue', 'operations', 'retention', 'limits'] as $section) {
            if (! is_array(Config::get('provider-events.'.$section))) {
                throw new \InvalidArgumentException($section);
            }
        }
        $settings = array_replace_recursive($defaults, Config::array('provider-events'));
        Arr::set($settings, 'processing.backoff', Config::get('provider-events.processing.backoff', Arr::get($defaults, 'processing.backoff')));
        $seconds = intdiv(PHP_INT_MAX - Time::now(), 1000000);
        foreach (Arr::dot($defaults) as $key => $default) {
            if (str_starts_with($key, 'processing.backoff.')) {
                continue;
            }
            $value = Arr::get($settings, $key);
            if ($default === null) {
                if ($value !== null && (! is_string($value) || mb_trim($value, encoding: 'UTF-8') === '')) {
                    throw new \InvalidArgumentException($key);
                }

                continue;
            }
            $maximum = match ($key) {
                'processing.lease', 'processing.dispatch_grace' => $seconds,
                'retention.payload_days', 'retention.receipt_days', 'retention.identity_days' => intdiv($seconds, 86400),
                'operations.batch_size' => 1000,
                default => PHP_INT_MAX,
            };
            if (! is_int($value) || $value < 1 || $value > $maximum) {
                throw new \InvalidArgumentException($key);
            }
        }
        $backoff = Arr::get($settings, 'processing.backoff');
        // A retry reserves space for both the delay and the redispatch grace.
        $grace = Arr::get($settings, 'processing.dispatch_grace');
        if (! is_int($grace) || ! is_array($backoff) || ! array_is_list($backoff) || $backoff === []
            || array_any($backoff, static fn (mixed $delay): bool => ! is_int($delay) || $delay < 1 || $delay > $seconds - $grace)
            || Arr::get($settings, 'retention.identity_days') < Arr::get($settings, 'retention.payload_days')) {
            throw new \InvalidArgumentException('Invalid provider-events configuration');
        }
        Config::set('provider-events', $settings);
        if ($this->app->runningInConsole()) {
            $this->publishes(
                [__DIR__.'/../../config/provider-events.php' => $this->app->configPath('provider-events.php')],
                'provider-events-config',
            );
            $this->publishesMigrations(
                [__DIR__.'/../../database/migrations' => $this->app->databasePath('migrations')],
                'provider-events-migrations',
            );
            $this->commands([RecoverCommand::class, PruneCommand::class, StatusCommand::class]);
        }
    }
}
