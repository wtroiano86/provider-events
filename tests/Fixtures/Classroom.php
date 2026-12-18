<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Closure;
use WTroiano\ProviderEvents as P;
use WTroiano\ProviderEvents\Contracts\Adapter;
use WTroiano\ProviderEvents\Contracts\Handler;
use WTroiano\ProviderEvents\Decision;

final class Classroom implements Adapter, Handler
{
    public P\Inbound $inbound;

    public array $calls = [];

    public ?Closure $effect = null;

    public function parse(P\AdapterRequest $input): P\Inbound
    {
        if ($input->request->getContent() !== "signed\n") {
            return P\Inbound::forbidden('invalid_signature');
        }

        return $this->inbound;
    }

    public function handle(P\Delivery $delivery): Decision
    {
        $this->calls[] = $delivery;

        return $this->effect instanceof Closure ? ($this->effect)($delivery) : Decision::applied('attendance-1');
    }
}
