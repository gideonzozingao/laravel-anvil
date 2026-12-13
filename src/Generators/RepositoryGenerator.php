<?php

namespace Zuqongtech\LaravelAnvil\Generators;

use Zuqongtech\LaravelAnvil\Contracts\Generator;
use Zuqongtech\LaravelAnvil\Support\GenerationOptions;
use Zuqongtech\LaravelAnvil\Support\ModelMetadata;
use Zuqongtech\LaravelAnvil\Support\ProviderRegistrar;

/**
 * Generates three files for every model:
 *
 *  1. app/Repositories/Contracts/{Model}RepositoryInterface.php
 *  2. app/Repositories/{Model}Repository.php   (Eloquent implementation)
 *  3. app/Providers/RepositoryServiceProvider.php  (created once, appended per model)
 *
 * ENHANCEMENT: when config('anvil.generators.repositories.register_provider')
 * is true (default), RepositoryServiceProvider is also registered automatically
 * in bootstrap/providers.php (Laravel 11+) — no manual wiring required. The
 * registration is idempotent and falls back to bootstrap/app.php / config/app.php
 * on older applications.
 */
final class RepositoryGenerator implements Generator
{
    #[\Override]
    public function supports(GenerationOptions $options): bool
    {
        return $options->repositories ?? false;
    }

    /**
     * @psalm-return 'Repository'
     */
    #[\Override]
    public function getName(): string
    {
        return 'Repository';
    }

    /**
     * @return array[]
     *
     * @psalm-return list{array, array, array}
     */
    #[\Override]
    public function generate(ModelMetadata $meta, GenerationOptions $options): array
    {
        $results = [];

        $results[] = $this->generateInterface($meta, $options);
        $results[] = $this->generateImplementation($meta, $options);
        $results[] = $this->ensureServiceProvider($meta, $options);

        return $results;
    }

    // -----------------------------------------------------------------------
    // Interface
    // -----------------------------------------------------------------------

    /**
     * @return string[]
     *
     * @psalm-return array{type: non-falsy-string, name: non-falsy-string, path: non-falsy-string, status: 'skipped', reason: 'already exists'}|array{type: non-falsy-string, name: non-falsy-string, path: non-falsy-string, status: 'success'}
     */
    protected function generateInterface(ModelMetadata $meta, GenerationOptions $options): array
    {
        $name = $meta->model.'RepositoryInterface';
        $dir = app_path('Repositories/Contracts');
        $path = "{$dir}/{$name}.php";

        if (file_exists($path) && ! $options->force) {
            return ['type' => $this->getName().'Interface', 'name' => $name, 'path' => $path, 'status' => 'skipped', 'reason' => 'already exists'];
        }

        $namespace = $options->getNamespace();
        $fullModel = trim($namespace, '\\').'\\'.$meta->model;
        $model = $meta->model;
        $pk = $meta->primaryKey ?? 'id';
        $pkType = $this->pkPhpType($meta);

        $softDeleteMethods = $meta->softDeletes ? <<<PHP

                        /**
                         * Retrieve a soft-deleted model by primary key.
                         */
                        public function findTrashed({$pkType} \${$pk}): {$model};

                        /**
                         * Return only trashed records, paginated.
                         */
                        public function paginateTrashed(int \$perPage = 15): \Illuminate\Pagination\LengthAwarePaginator;
                    PHP
            : '';

        $content = <<<PHP
            <?php

            namespace App\Repositories\Contracts;

            use {$fullModel};
            use Illuminate\Pagination\LengthAwarePaginator;

            interface {$name}
            {
                /**
                 * Return paginated records, optionally filtered.
                 *
                 * @param  array<string, mixed>  \$filters
                 */
                public function paginate(int \$perPage = 15, array \$filters = []): LengthAwarePaginator;

                /**
                 * Find by primary key or throw ModelNotFoundException.
                 */
                public function findOrFail({$pkType} \${$pk}): {$model};

                /**
                 * Create a new record.
                 *
                 * @param  array<string, mixed>  \$data
                 */
                public function create(array \$data): {$model};

                /**
                 * Update an existing record.
                 *
                 * @param  array<string, mixed>  \$data
                 */
                public function update({$model} \$model, array \$data): {$model};

                /**
                 * Delete a record.
                 */
                public function delete({$model} \$model): void;
            {$softDeleteMethods}
            }

        PHP;

        if (! $options->dryRun) {
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($path, $content);
        }

        return ['type' => $this->getName().'Interface', 'name' => $name, 'path' => $path, 'status' => 'success'];
    }

    // -----------------------------------------------------------------------
    // Eloquent implementation
    // -----------------------------------------------------------------------

    /**
     * @return string[]
     *
     * @psalm-return array{type: string, name: non-falsy-string, path: '/home/gzozingao/workspace/projects/onzaec-digitals/opensource-projects/laravel-anvil/vendor/orchestra/testbench-core/laravel/app', status: 'skipped', reason: 'already exists'}|array{type: string, name: non-falsy-string, path: '/home/gzozingao/workspace/projects/onzaec-digitals/opensource-projects/laravel-anvil/vendor/orchestra/testbench-core/laravel/app', status: 'success'}
     */
    protected function generateImplementation(ModelMetadata $meta, GenerationOptions $options): array
    {
        $name = $meta->model.'Repository';
        $path = app_path("Repositories/{$name}.php");

        if (file_exists($path) && ! $options->force) {
            return ['type' => $this->getName(), 'name' => $name, 'path' => $path, 'status' => 'skipped', 'reason' => 'already exists'];
        }

        $namespace = $options->getNamespace();
        $fullModel = trim($namespace, '\\').'\\'.$meta->model;
        $model = $meta->model;
        $iface = $model.'RepositoryInterface';
        $variable = lcfirst($model);
        $pk = $meta->primaryKey ?? 'id';
        $pkType = $this->pkPhpType($meta);

        // Order by a column that actually exists. `latest()` defaults to
        // created_at, which blows up on tables without timestamps (e.g. legacy
        // or framework-managed tables like auth_group).
        $orderColumn = $this->orderColumn($meta);
        $orderExpr = $orderColumn !== null ? "->latest('{$orderColumn}')" : '';

        $softDeleteMethods = $meta->softDeletes ? <<<PHP


                public function findTrashed({$pkType} \${$pk}): {$model}
                {
                    return {$model}::onlyTrashed()->findOrFail(\${$pk});
                }

                public function paginateTrashed(int \$perPage = 15): LengthAwarePaginator
                {
                    return {$model}::onlyTrashed(){$orderExpr}->paginate(\$perPage);
                }
            PHP
            : '';

        $content = <<<PHP
                <?php

                namespace App\Repositories;

                use {$fullModel};
                use App\Repositories\Contracts\\{$iface};
                use Illuminate\Pagination\LengthAwarePaginator;

                class {$name} implements {$iface}
                {
                    public function __construct(
                        protected readonly {$model} \$model,
                    ) {}

                    public function paginate(int \$perPage = 15, array \$filters = []): LengthAwarePaginator
                    {
                        \$query = \$this->model->newQuery();

                        foreach (\$filters as \$column => \$value) {
                            if (\$value !== null && \$value !== '') {
                                \$query->where(\$column, \$value);
                            }
                        }

                        return \$query{$orderExpr}->paginate(\$perPage);
                    }

                    public function findOrFail({$pkType} \${$pk}): {$model}
                    {
                        return \$this->model->findOrFail(\${$pk});
                    }

                    public function create(array \$data): {$model}
                    {
                        return \$this->model->create(\$data);
                    }

                    public function update({$model} \${$variable}, array \$data): {$model}
                    {
                        \${$variable}->update(\$data);

                        return \${$variable};
                    }

                    public function delete({$model} \${$variable}): void
                    {
                        \${$variable}->delete();
                    }
                {$softDeleteMethods}
                }

        PHP;

        if (! $options->dryRun) {
            $dir = dirname($path);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($path, $content);
        }

        return ['type' => $this->getName(), 'name' => $name, 'path' => $path, 'status' => 'success'];
    }

    // -----------------------------------------------------------------------
    // RepositoryServiceProvider — created once, bindings appended, auto-registered
    // -----------------------------------------------------------------------

    /**
     * @return (string|string[])[]
     *
     * @psalm-return array{type: non-falsy-string, name: 'RepositoryServiceProvider', path: '/home/gzozingao/workspace/projects/onzaec-digitals/opensource-projects/laravel-anvil/vendor/orchestra/testbench-core/laravel/app/Providers/RepositoryServiceProvider.php', status: 'dry-run'}|array{type: non-falsy-string, name: 'RepositoryServiceProvider', path: '/home/gzozingao/workspace/projects/onzaec-digitals/opensource-projects/laravel-anvil/vendor/orchestra/testbench-core/laravel/app/Providers/RepositoryServiceProvider.php', status: 'success'|'updated', registration: array{status: 'disabled'}|array{target: string, status: string, path?: string, reason?: string}}
     */
    protected function ensureServiceProvider(ModelMetadata $meta, GenerationOptions $options): array
    {
        $path = app_path('Providers/RepositoryServiceProvider.php');

        $model = $meta->model;
        $repoClass = "\\App\\Repositories\\{$model}Repository";
        $ifaceClass = "\\App\\Repositories\\Contracts\\{$model}RepositoryInterface";
        $modelClass = trim($options->getNamespace(), '\\')."\\{$model}";

        $bindingLine = "        \$this->app->bind({$ifaceClass}::class, fn () => new {$repoClass}(new \\{$modelClass}()));";

        if ($options->dryRun) {
            return ['type' => $this->getName().'Provider', 'name' => 'RepositoryServiceProvider', 'path' => $path, 'status' => 'dry-run'];
        }

        $created = false;

        if (! file_exists($path)) {
            $content = <<<PHP
                    <?php

                    namespace App\Providers;

                    use Illuminate\Support\ServiceProvider;

                    class RepositoryServiceProvider extends ServiceProvider
                    {
                        public function register(): void
                        {
                    {$bindingLine}
                        }
                    }

                    PHP;
            $dir = dirname($path);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($path, $content);
            $created = true;
        } else {
            $existing = file_get_contents($path);

            if (! str_contains($existing, "{$model}RepositoryInterface")) {
                $updated = str_replace(
                    "    }\n}",
                    "{$bindingLine}\n    }\n}",
                    $existing,
                );
                file_put_contents($path, $updated);
            }
        }

        // ── Auto-register the provider in the application bootstrap ──────────
        $registration = ['status' => 'disabled'];
        if (config('anvil.generators.repositories.register_provider', true)) {
            $registrar = new ProviderRegistrar($options->dryRun);
            $registration = $registrar->registerProvider('App\\Providers\\RepositoryServiceProvider');
        }

        return [
            'type' => $this->getName().'Provider',
            'name' => 'RepositoryServiceProvider',
            'path' => $path,
            'status' => $created ? 'success' : 'updated',
            'registration' => $registration,
        ];
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Pick a column to order paginated listings by, guaranteed to exist on the
     * table: created_at (when the table has timestamps) → primary key →
     * "id" → first column → null (only when the table has no columns).
     * Returning null means "no ORDER BY", which keeps the query valid on tables
     * that have nothing sensible to sort on.
     */
    protected function orderColumn(ModelMetadata $meta): ?string
    {
        $columns = array_column($meta->columns, 'name');

        if (in_array('created_at', $columns, true)) {
            return 'created_at';
        }

        $pk = $meta->primaryKey;
        if (is_string($pk) && $pk !== '' && in_array($pk, $columns, true)) {
            return $pk;
        }

        if (in_array('id', $columns, true)) {
            return 'id';
        }

        return $columns[0] ?? null;
    }

    protected function pkPhpType(ModelMetadata $meta): string
    {
        if (empty($meta->primaryKey)) {
            return 'int|string';
        }

        $pk = $meta->primaryKey;
        $col = collect($meta->columns)->firstWhere('name', $pk);

        if (! $col) {
            return 'int|string';
        }

        $type = strtolower(preg_replace('/\(.*\)/', '', $col['type'] ?? ''));

        if (in_array($type, ['uuid', 'char', 'varchar', 'string'])) {
            return 'string';
        }

        return 'int';
    }
}
