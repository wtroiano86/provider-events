<?php

declare(strict_types=1);
use WTroiano\ProviderEvents\ProviderEvent;
use WTroiano\ProviderEvents\Result;

arch()->preset()->php();
arch()->preset()->strict();
arch()->preset()->security();
arch()->preset()->laravel();
arch('domain values are independent of persistence')->expect([ProviderEvent::class, Result::class])->not->toUse('Illuminate\Database');
