<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Support;

final class Guard
{
    public static function text(string $value, int $length): void
    {
        if (strlen($value) > 4 * $length || mb_trim($value, encoding: 'UTF-8') === '' || str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $length) {
            throw new \InvalidArgumentException('Invalid text');
        }
    }

    public static function label(?string $value): void
    {
        if ($value !== null) {
            self::text($value, 100);
        }
    }

    public static function code(string $value): void
    {
        if (! preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,99}$/D', $value)) {
            throw new \InvalidArgumentException('Invalid reason');
        }
    }

    public static function identifier(string $value): void
    {
        if (strlen($value) > 255) {
            throw new \InvalidArgumentException;
        }
        self::text($value, 255);
    }

    public static function id(string $value): void
    {
        if (! preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $value)) {
            throw new \InvalidArgumentException;
        }
    }
}
