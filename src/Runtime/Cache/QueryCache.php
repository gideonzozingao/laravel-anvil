<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Runtime\Cache;

use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;

/**
 * Read-through cache for query results.
 *
 * Responsibilities, in the order they matter:
 *
 *   1. Never return wrong data. Bypass entirely inside transactions, when the
 *      model opts out, or when the caller explicitly asks for fresh data.
 *   2. Survive a cache miss under load. A cold key hit by 500 concurrent
 *      requests must produce one database query, not 500.
 *   3. Be observable. Every call records HIT / MISS / STALE / BYPASS so the
 *      layer can be measured instead of believed.
 */
final class QueryCache
{
    public const string HIT = 'HIT';

    public const string MISS = 'MISS';

    public const string STALE = 'STALE';

    public const string BYPASS = 'BYPASS';

    /** @var array<string, int> Outcome tallies for the current request. */
    private array $stats = [self::HIT => 0, self::MISS => 0, self::STALE => 0, self::BYPASS => 0];

    private ?string $lastOutcome = null;

    private bool $bypassRequested = false;

    private function keys(): CacheKey
    {
        return $this->keys ?? new CacheKey($this->policy, $this->stamps);
    }

    /**
     * Miss path without stale-while-revalidate: one caller computes, the rest
     * wait briefly for the result.
     *
     * A failure to acquire is not an error — after the wait the value is
     * normally there. If it still is not, computing it directly is correct and
     * merely slower; refusing to answer would not be.
     */
    private function rememberWithLock(Repository $store, string $key, int $ttl, Closure $callback): mixed
    {
        $seconds = $this->policy->lockSeconds();

        try {
            $lock = $store->getStore() instanceof LockProvider
                ? $store->getStore()->lock($key.':lock', $seconds)
                : null;
        } catch (\Throwable) {
            $lock = null;
        }

        if ($lock === null) {
            $this->record(self::MISS);
            $value = $callback();
            $store->put($key, $this->wrap($value), $ttl);

            return $value;
        }

        try {
            $lock->block($seconds);

            // Someone else may have populated it while we waited.
            $existing = $store->get($key);

            if ($existing !== null) {
                $this->record(self::STALE);

                return $this->unwrap($existing);
            }

            $this->record(self::MISS);
            $value = $callback();
            $store->put($key, $this->wrap($value), $ttl);

            return $value;
        } catch (\Throwable) {
            $this->record(self::MISS);

            return $callback();
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // Lock expired on its own; nothing to do.
            }
        }
    }

    private function shouldCache(string $model): bool
    {
        return ! $this->bypassRequested
            && $this->policy->usableRightNow()
            && $this->policy->enabledFor($model);
    }

    /**
     * Values are wrapped so that a legitimately cached null is distinguishable
     * from a miss. Without this, "this id does not exist" is re-queried on every
     * request — the exact lookup an attacker would hammer.
     *
     * @return array{v: mixed}
     */
    private function wrap(mixed $value): array
    {
        return ['v' => $value];
    }

    private function unwrap(mixed $stored): mixed
    {
        return is_array($stored) && array_key_exists('v', $stored) ? $stored['v'] : $stored;
    }

    private function record(string $outcome): void
    {
        $this->lastOutcome = $outcome;
        $this->stats[$outcome] = ($this->stats[$outcome] ?? 0) + 1;
    }
}
