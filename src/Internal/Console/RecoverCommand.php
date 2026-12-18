<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Console;

use Illuminate\Console\Command;
use Illuminate\Container\Container;
use WTroiano\ProviderEvents\Internal\Persistence\Store;
use WTroiano\ProviderEvents\Internal\Processing\Processor;

final class RecoverCommand extends Command
{
    use BatchCommand;

    #[\Override]
    protected $signature = 'provider-events:recover {--limit=}';

    protected function executeBatch(int $limit, int $now): void
    {
        $store = Container::getInstance()->make(Store::class);
        $store->guard();

        $pending = $store->events()->select('id', 'recover_at as due')->where('status', 'pending')->where('recover_at', '<=', $now);
        $expired = $store->events()->select('id', 'lease_expires_at as due')->where('status', 'processing')->where('lease_expires_at', '<=', $now);
        $ids = $pending->unionAll($expired)->orderBy('due')->orderBy('id')->limit($limit)->pluck('id')->map(static fn (mixed $id): string => is_string($id) ? $id : throw new \UnexpectedValueException);
        $this->process('recover', $ids, Container::getInstance()->make(Processor::class)->recover(...));
    }
}
