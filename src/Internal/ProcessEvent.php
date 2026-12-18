<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal;

use Illuminate\Contracts\Queue\ShouldQueue;
use WTroiano\ProviderEvents\Internal\Processing\Processor;

final class ProcessEvent implements ShouldQueue
{
    // Package writes have already committed. Do not defer to another connection.
    public bool $afterCommit {
        get => false;
    }

    public function __construct(public readonly string $id) {}

    public function handle(Processor $processor): void
    {
        $processor->run($this->id);
    }
}
