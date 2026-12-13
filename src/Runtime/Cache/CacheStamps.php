<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Runtime\Cache;

/**
 * Per-model generation counters — the invalidation mechanism.
 *
 * WHY STAMPS INSTEAD OF CACHE TAGS
 *
 * Tags look like the obvious answer and are the wrong one here:
 *
 *   - The file, database and array stores do not support them at all, so a
 *     package that relies on tags only works on Redis/Memcached.
 *   - Flushing a tag on Redis does not delete the members; it invalidates the
 *     tag set and leaves the entries as orphans until they expire anyway.
 *   - Deleting by pattern needs SCAN across the keyspace, which is O(keys).
 *
 * A stamp is one integer per model, embedded in every key derived from that
 * model. Bumping it makes every existing key unreachable in a single atomic
 * increment, on every store, in O(1). Old entries are never read again and are
 * reclaimed by their own TTL.
 *
 * The trade-off, stated plainly: superseded entries occupy memory until they
 * expire. With the default TTLs that is at most a few minutes of garbage, which
 * is a good price for correctness on every driver.
 *
 * WHY A MISSING STAMP INITIALISES FROM THE CLOCK
 *
 * If a lost stamp restarted at 1, and entries written under the previous
 * generation 1 were still live, those stale entries would become readable
 * again — cache eviction would resurrect old data. Seeding from the current
 * unix timestamp means a stamp can never re-enter a range it has already used,
 * so the worst case after a cache flush is a cold cache, not a wrong one.
 */
final class CacheStamps
{
    /** @var array<string, int> Per-request memo so one request reads each stamp once. */
    private array $memo = [];

    /**
     * @psalm-return non-falsy-string
     */
    private function stampKey(string $model): string
    {
        return $this->policy->prefix().':stamp:'.$this->policy->normaliseModel($model);
    }

    /**
     * @psalm-return int<1, max>
     */
    private function seed(): int
    {
        return time();
    }
}
