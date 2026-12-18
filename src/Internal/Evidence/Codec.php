<?php

declare(strict_types=1);

namespace WTroiano\ProviderEvents\Internal\Evidence;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use WTroiano\ProviderEvents\Internal\Persistence\Record;
use WTroiano\ProviderEvents\Internal\Support\Guard;
use WTroiano\ProviderEvents\ProviderEvent;
use WTroiano\ProviderEvents\Scope;

final class Codec
{
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static function key(string $integration, ?Scope $scope, string $type = 'scope', ?string $id = null): string
    {
        $data = ['provider-events', 1, $type, $scope?->tenant, $integration, $scope?->account];
        if ($id !== null) {
            $data[] = $id;
        }

        return hash('sha256', json_encode($data, self::FLAGS));
    }

    public static function encode(ProviderEvent $event): string
    {
        Guard::identifier($event->eventId);
        if ($event->activityId !== null) {
            Guard::identifier($event->activityId);
        }
        Guard::text($event->kind, 150);
        if ($event->version < 1 || $event->version > 2147483647) {
            throw new InvalidArgumentException;
        }
        $remaining = Config::integer('provider-events.limits.payload_bytes');
        $prefix = json_encode(
            [
                $event->eventId,
                $event->kind,
                $event->activityId,
                self::occurred($event),
                $event->version,
            ],
            self::FLAGS,
        );
        $remaining -= strlen($prefix) + 1;

        return substr($prefix, 0, -1).','.self::facts($event->facts, $remaining).']';
    }

    private static function occurred(ProviderEvent $event): ?string
    {
        $utc = $event->occurredAt?->setTimezone(new \DateTimeZone('UTC'));
        if (! $utc instanceof \DateTimeImmutable) {
            return null;
        }
        $encoded = $utc->format('Y-m-d\TH:i:s.u\Z');
        // V1 stores a four-digit year. Check after converting the offset to UTC.
        if (! preg_match('/^-?[0-9]{4}-/', $encoded) || new \DateTimeImmutable($encoded)->format('U.u') !== $utc->format('U.u')) {
            throw new InvalidArgumentException;
        }

        return $encoded;
    }

    /** @param array<string,mixed> $values */
    private static function facts(array $values, int $remaining): string
    {
        $limit = Config::integer('provider-events.limits.facts_depth');
        $json = '';
        // Suspend each parent iterator while encoding its child. This keeps deep
        // evidence off the PHP call stack and only builds one output buffer.
        $stack = [self::tokens($values, true, $remaining)];
        while ($stack !== []) {
            $iterator = array_last($stack);
            if (! $iterator->valid()) {
                array_pop($stack);

                continue;
            }
            $token = $iterator->current();
            $iterator->next();
            if (is_array($token)) {
                if (count($stack) >= $limit) {
                    throw new InvalidArgumentException;
                }
                $stack[] = self::tokens($token, false, $remaining);

                continue;
            }
            $remaining -= strlen($token);
            if ($remaining < 0) {
                throw new InvalidArgumentException;
            }
            $json .= $token;
        }

        return $json;
    }

    /**
     * @param  array<array-key,mixed>  $values
     * @return \Generator<int, string|array<array-key,mixed>>
     */
    private static function tokens(array $values, bool $root, int &$remaining): \Generator
    {
        if ($remaining < 2 + max(0, count($values) * 2 - 1)) {
            throw new InvalidArgumentException;
        }
        $list = ! $root && array_is_list($values);
        if (! $list) {
            $budget = $remaining;
            foreach ($values as $key => $_) {
                if (! is_string($key) || ($budget -= strlen($key) + 4) < 0) {
                    throw new InvalidArgumentException;
                }
            }
            ksort($values, SORT_STRING);
        }
        yield $list ? '[' : '{';
        foreach ($values as $key => $value) {
            if ($key !== array_key_first($values)) {
                yield ',';
            }
            if (! $list) {
                yield json_encode($key, self::FLAGS).':';
            }
            if (is_array($value)) {
                yield $value;
            } elseif (is_null($value) || is_int($value) || is_bool($value) || (is_string($value) && strlen($value) <= $remaining)) {
                yield json_encode($value, self::FLAGS);
            } else {
                throw new InvalidArgumentException;
            }
        }
        yield $list ? ']' : '}';
    }

    // A container needs at least two bytes. Bound the JSON parser by the
    // retained envelope itself, independent of subsequent intake limits.
    /** @return positive-int */
    private static function jsonDepth(string $json): int
    {
        return intdiv(strlen($json), 2) + 2;
    }

    /** @return list<mixed> */
    private static function decode(string $json): array
    {
        $data = json_decode($json, true, self::jsonDepth($json), JSON_THROW_ON_ERROR);
        if (! is_array($data) || ! array_is_list($data) || count($data) !== 6) {
            throw new InvalidArgumentException;
        }

        return $data;
    }

    public static function fingerprint(string $encoded, int $format): string
    {
        if ($format !== 1) {
            throw new \UnexpectedValueException('Unknown evidence format');
        }
        [, $kind, $activity, $at, , $facts] = self::decode($encoded);

        return hash(
            'sha256',
            json_encode(
                ['provider-events', 1, 'evidence', $kind, $activity, $at, $facts === [] ? (object) [] : $facts],
                self::FLAGS,
                self::jsonDepth($encoded),
            ),
        );
    }

    public static function read(Record $row, bool $joinedOriginal = false): ?ProviderEvent
    {
        $payload = $joinedOriginal ? $row->original_payload : $row->payload;
        $version = $joinedOriginal ? $row->original_version : $row->version;
        $fingerprint = $joinedOriginal ? $row->original_digest : $row->fingerprint;
        if ($payload === null) {
            return null;
        }
        try {
            $json = Crypt::decryptString($payload);
            if (self::fingerprint($json, $row->storage_version) !== $fingerprint) {
                return null;
            }
            [$id, $kind, $activity, $time, $schema, $facts] = self::decode($json);
            if ($schema !== $version || ! is_string($id) || ! is_string($kind) || (! is_string($activity) && $activity !== null) || (! is_string($time) && $time !== null) || ! is_array($facts)) {
                return null;
            }

            // The evidence fingerprint deliberately excludes the provider ID.
            $scope = new Scope($row->tenant, $row->account);
            if (self::key($row->integration, $scope, 'event', $id) !== $row->event_key) {
                return null;
            }
            $map = [];
            foreach ($facts as $key => $value) {
                if (! is_string($key)) {
                    return null;
                }
                $map[$key] = $value;
            }

            return new ProviderEvent($id, $kind, $activity, $time === null ? null : new \DateTimeImmutable($time), $map, $version);
        } catch (\Throwable) {
            return null;
        }
    }
}
