<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Support;

use DateTimeImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

final class Time
{
    public static function now(): int
    {
        return self::micros(Carbon::now());
    }

    public static function micros(\DateTimeInterface $date): int
    {
        return $date->getTimestamp() * 1000000 + (int) $date->format('u');
    }

    public static function date(int $us): DateTimeImmutable
    {
        return DateTimeImmutable::createFromTimestamp(intdiv($us, 1000000))->modify(($us % 1000000).' microseconds')->setTimezone(new \DateTimeZone('UTC'));
    }

    public static function optional(?int $us): ?DateTimeImmutable
    {
        return $us === null ? null : self::date($us);
    }

    public static function expiry(int $from, string $type): int
    {
        return $from + Config::integer('provider-events.retention.'.$type.'_days') * 86400000000;
    }

    /** @return array<string,int> */
    public static function deadlines(int $from): array
    {
        return ['expires_at' => self::expiry($from, 'identity'), 'payload_expires_at' => self::expiry($from, 'payload')];
    }

    /** @return array{available_at:int,recover_at:int} */
    public static function schedule(int $at): array
    {
        return [
            'available_at' => $at,
            'recover_at' => $at + Config::integer('provider-events.processing.dispatch_grace') * 1000000,
        ];
    }
}
