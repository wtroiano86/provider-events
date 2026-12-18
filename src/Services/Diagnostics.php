<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents;

use WTroiano\ProviderEvents\Internal\Evidence\Codec;

final readonly class Diagnostics
{
    public function __construct(private Internal\Operations\Reports $reports) {}

    public function status(StatusQuery $input): StatusReport
    {
        return $this->reports->report(Codec::key($input->integration, $input->scope));
    }
}
