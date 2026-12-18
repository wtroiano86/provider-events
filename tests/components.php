<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Encryption\Encrypter;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use WTroiano\ProviderEvents as P;

require getcwd().'/components/vendor/autoload.php';

$fixture = new class implements P\Contracts\Adapter, P\Contracts\Handler
{
    public function parse(P\AdapterRequest $input): P\Inbound
    {
        return P\Inbound::event(new P\ProviderEvent('fixture', 'test'));
    }

    public function handle(P\Delivery $delivery): P\Decision
    {
        return P\Decision::applied('handled');
    }
};

$container = new class extends Container
{
    public function runningInConsole(): bool
    {
        return false;
    }
};
Container::setInstance($container);
Facade::setFacadeApplication($container);
$container->instance('config', new Repository);
$container->instance('events', new Dispatcher($container));
$container->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
$db = new Manager($container);
$db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true]);
$container->instance('db', $db->getDatabaseManager());

$provider = new P\ProviderEventsServiceProvider($container);
$provider->register();
$provider->boot();
$migration = require getcwd().'/components/vendor/wtroiano/provider-events/database/migrations/2026_12_01_000000_create_provider_events_tables.php';
$migration->up();

$container->make(P\Registry::class)->register(new P\Integration(
    'fixture', $fixture::class, $fixture::class, callback: P\Mode::Immediate,
));
$response = $container->make(P\Receiver::class)->callback(new P\ReceiveRequest(Request::create('/'), 'fixture'));
if ($response->getStatusCode() !== 200 || $db->getConnection()->table('provider_events')->sole()->reference !== 'handled') {
    throw new RuntimeException('Component-only callback failed');
}
echo "Component-only callback verified\n";
