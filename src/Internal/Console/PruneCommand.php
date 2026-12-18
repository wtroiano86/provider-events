<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Console;

use Illuminate\Console\Command;
use Illuminate\Container\Container;
use WTroiano\ProviderEvents\Internal\Operations\Retention;

final class PruneCommand extends Command
{
    use BatchCommand;

    #[\Override]
    protected $signature = 'provider-events:prune {--limit=} {--execute}';

    protected function executeBatch(int $limit, int $now): void
    {
        $retention = Container::getInstance()->make(Retention::class);
        $execute = (bool) $this->option('execute');
        foreach ($retention->batch($limit, $now, $execute) as $action => $ids) {
            $this->process($action, $ids, $execute ? static fn (string $id): bool => $retention->prune($action, $id, $now) : null);
        }
    }
}
