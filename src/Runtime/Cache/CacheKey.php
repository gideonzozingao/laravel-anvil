<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Runtime\Cache;

/**
 * Builds cache keys.
 *
 * Shape:
 *
 *   anvil:v1:api_key:list:api_key@1712…+user@1712…:auth:default:7:9f3c1a…
 *   │     │  │        │    │                       │            │
 *   │     │  │        │    │                       │            └ descriptor digest
 *   │     │  │        │    │                       └ scope (who is asking)
 *   │     │  │        │    └ composite dependency stamps
 *   │     │  │        └ profile (volatility class)
 *   │     │  └ model
 *   │     └ key schema version — bump to orphan every key after a shape change
 *   └ configurable prefix
 *
 * The readable segments are there so a human staring at `redis --scan` output can
 * tell what a key is for. The digest at the end carries the parts that vary
 * without bound.
 *
 * TWO THINGS THE DIGEST MUST INCLUDE AND ONE IT MUST NOT
 *
 * Must: every input that changes the result — page, page size, sort column and
 * direction, filters, eager loads, and the API version, because v1 and v2 shape
 * the same row differently and share this cache.
 *
 * Must: bound parameter VALUES when keying off a query. A digest of the SQL
 * template alone collides across every distinct binding, which is the classic
 * way to serve one tenant's rows to another.
 *
 * Must not: anything unstable across processes — closures, object identity,
 * `spl_object_hash`. A key that differs between php-fpm workers never hits.
 */
final readonly class CacheKey
{
    /**
     * Bump when the meaning of any key segment changes, to orphan the old
     * generation instead of misreading it.
     */
    private const string SCHEMA = 'v1';

    /**
     * Recursively sort and flatten into JSON-stable values.
     */
    private function normalise(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];

            foreach ($value as $k => $v) {
                $out[$k] = $this->normalise($v);
            }

            if (! array_is_list($out)) {
                ksort($out);
            }

            return $out;
        }

        return $this->scalarise($value);
    }

    private function scalarise(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format('c'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \UnitEnum => $value->name,
            // Anything with a stable string form is fine; object identity is not.
            is_object($value) && method_exists($value, '__toString') => (string) $value,
            is_object($value) => $value::class,
            default => gettype($value),
        };
    }
}
