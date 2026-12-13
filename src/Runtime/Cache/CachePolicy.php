<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Runtime\Cache;

use Illuminate\Support\Facades\Cache;

/**
 * Every "should we cache this, and for how long" decision, in one place.
 *
 * Resolution order for any model is: per-model override -> named profile ->
 * global default. So a volatile table can opt out entirely and a lookup table
 * can be cached for an hour without touching generated code.
 */
final class CachePolicy
{
    /** Query shapes with distinct volatility, hence distinct TTLs. */
    public const string PROFILE_SINGLE = 'single';

    public const string PROFILE_LIST = 'list';

    public const string PROFILE_AGGREGATE = 'aggregate';

    public const string PROFILE_REFERENCE = 'reference';

    /** @var array<string, array<string, mixed>> Resolved per-model config, memoised per request. */
    private array $resolved = [];

    /**
     * @psalm-return non-falsy-string
     */
    private function authScope(): string
    {
        try {
            if (! app()->bound('auth')) {
                return 'guest';
            }

            $guard = auth();
            $id = $guard->id();

            if ($id === null) {
                return 'guest';
            }

            // Guard name included: the same numeric id under two guards is two
            // different principals.
            $name = method_exists($guard, 'getDefaultDriver') ? (string) $guard->getDefaultDriver() : 'default';

            return $name.':'.$id;
        } catch (\Throwable) {
            // Console runs, queue workers, anything without a session: treat as
            // its own bucket rather than sharing the public one.
            return 'no-context';
        }
    }

    private function tenantScope(): string
    {
        $resolver = config('anvil.cache.tenant_resolver');

        if (is_callable($resolver)) {
            $tenant = $resolver();

            if (is_scalar($tenant) && (string) $tenant !== '') {
                return 'tenant:'.$tenant;
            }
        }

        // Falling back to auth rather than 'public': a misconfigured tenant
        // resolver must not collapse every tenant into one shared bucket.
        return $this->authScope();
    }

    /** @return array<string, mixed> */
    private function forModel(string $model): array
    {
        $model = ltrim($model, '\\');

        if (isset($this->resolved[$model])) {
            return $this->resolved[$model];
        }

        $models = (array) config('anvil.cache.models', []);
        $config = (array) ($models[$model] ?? $models[class_basename($model)] ?? []);

        // A named profile expands into the ttl map, then explicit keys win.
        if (isset($config['profile']) && is_string($config['profile'])) {
            $profile = (array) config("anvil.cache.profiles.{$config['profile']}", []);
            $config = array_replace_recursive($profile, $config);
        }

        return $this->resolved[$model] = $config;
    }

    private function defaultTtl(string $profile): int
    {
        return match ($profile) {
            self::PROFILE_SINGLE => 300,
            self::PROFILE_LIST => 60,
            self::PROFILE_AGGREGATE => 30,
            self::PROFILE_REFERENCE => 3600,
            default => 60,
        };
    }
}
