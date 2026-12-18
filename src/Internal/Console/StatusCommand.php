<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Console;

use Illuminate\Console\Command;
use WTroiano\ProviderEvents\Internal\Operations\Reports;

final class StatusCommand extends Command
{
    #[\Override]
    protected $signature = 'provider-events:status';

    public function handle(Reports $reports): int
    {
        try {
            $this->line(json_encode($reports->report(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('Status unavailable');

            return self::FAILURE;
        }
    }
}
