<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Console;

use Illuminate\Support\Facades\Config;
use WTroiano\ProviderEvents\Internal\Support\Time;

trait BatchCommand
{
    abstract protected function executeBatch(int $limit, int $now): void;

    private bool $failed = false;

    private function hasFailed(): bool
    {
        return $this->failed;
    }

    public function handle(): int
    {
        $this->failed = false;
        $limit = $this->input->hasParameterOption('--limit')
            ? $this->option('limit')
            : Config::integer('provider-events.operations.batch_size');
        if (! is_scalar($limit) || ! preg_match('/^(?:[1-9][0-9]{0,2}|1000)$/D', (string) $limit)) {
            $this->error('Limit must be 1–1000');

            return self::INVALID;
        }
        try {
            $this->executeBatch((int) $limit, Time::now());
        } catch (\Throwable) {
            $this->error('Batch failed');

            return self::FAILURE;
        }

        return $this->hasFailed() ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  iterable<string>  $ids
     * @param  (callable(string):bool)|null  $operation
     */
    protected function process(string $action, iterable $ids, ?callable $operation): void
    {
        $examined = 0;
        $changed = 0;
        $skipped = 0;
        $failed = 0;
        foreach ($ids as $id) {
            $examined++;
            try {
                if (! $operation || $operation($id)) {
                    $changed++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable) {
                $failed++;
                $this->failed = true;
            }
        }
        $label = $operation ? 'changed' : 'eligible';
        $this->line("$action examined=$examined $label=$changed skipped=$skipped failed=$failed");
    }
}
