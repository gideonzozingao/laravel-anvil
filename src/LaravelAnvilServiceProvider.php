<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil;

use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Zuqongtech\LaravelAnvil\Console\DiffCommand;
use Zuqongtech\LaravelAnvil\Console\DocsSyncCommand;
use Zuqongtech\LaravelAnvil\Console\DoctorCommand;
use Zuqongtech\LaravelAnvil\Console\ForgeAppScaffold;
use Zuqongtech\LaravelAnvil\Console\ForgeAuth;
use Zuqongtech\LaravelAnvil\Console\ForgeClient;
use Zuqongtech\LaravelAnvil\Console\ForgeDesignSystem;
use Zuqongtech\LaravelAnvil\Console\ForgeGraphQL;
use Zuqongtech\LaravelAnvil\Console\ForgeOpenApi;
use Zuqongtech\LaravelAnvil\Console\ForgeOpenApiDocs;
use Zuqongtech\LaravelAnvil\Console\ForgeWebApp;
use Zuqongtech\LaravelAnvil\Console\FrontendCommand;
use Zuqongtech\LaravelAnvil\Console\InstallSwaggerUi;
use Zuqongtech\LaravelAnvil\Console\PolishCommand;
use Zuqongtech\LaravelAnvil\Frontend\ControlResolver;
use Zuqongtech\LaravelAnvil\Frontend\FrontendScaffold;
use Zuqongtech\LaravelAnvil\Frontend\StubLocator;
use Zuqongtech\LaravelAnvil\Generators\ApiControllerGenerator;
use Zuqongtech\LaravelAnvil\Generators\ApiFormRequestGenerator;
use Zuqongtech\LaravelAnvil\Generators\ApiResourceGenerator;
use Zuqongtech\LaravelAnvil\Generators\ApiRouteGenerator;
use Zuqongtech\LaravelAnvil\Generators\ApiServiceGenerator;
use Zuqongtech\LaravelAnvil\Generators\ControllerGenerator;
use Zuqongtech\LaravelAnvil\Generators\EnumGenerator;
use Zuqongtech\LaravelAnvil\Generators\EventGenerator;
use Zuqongtech\LaravelAnvil\Generators\FactoryGenerator;
use Zuqongtech\LaravelAnvil\Generators\ForceJsonServiceProviderGenerator;
use Zuqongtech\LaravelAnvil\Generators\FormRequestGenerator;
use Zuqongtech\LaravelAnvil\Generators\GateGenerator;
use Zuqongtech\LaravelAnvil\Generators\ListenerGenerator;
use Zuqongtech\LaravelAnvil\Generators\LivewireComponentGenerator;
use Zuqongtech\LaravelAnvil\Generators\MigrationGenerator;
use Zuqongtech\LaravelAnvil\Generators\ObserverGenerator;
use Zuqongtech\LaravelAnvil\Generators\OpenApi\OpenApiPathGenerator;
use Zuqongtech\LaravelAnvil\Generators\OpenApi\OpenApiRootGenerator;
use Zuqongtech\LaravelAnvil\Generators\OpenApi\OpenApiSchemaGenerator;
use Zuqongtech\LaravelAnvil\Generators\PolicyGenerator;
use Zuqongtech\LaravelAnvil\Generators\RepositoryGenerator;
use Zuqongtech\LaravelAnvil\Generators\ResourceGenerator;
use Zuqongtech\LaravelAnvil\Generators\SeederGenerator;
use Zuqongtech\LaravelAnvil\Generators\ServiceGenerator;
use Zuqongtech\LaravelAnvil\Generators\TestGenerator;
use Zuqongtech\LaravelAnvil\Generators\ViewGenerator;
use Zuqongtech\LaravelAnvil\Generators\WebControllerGenerator;
use Zuqongtech\LaravelAnvil\Generators\WebRouteGenerator;
use Zuqongtech\LaravelAnvil\Http\DocsController;
use Zuqongtech\LaravelAnvil\Runtime\Cache\CacheInvalidationListener;
use Zuqongtech\LaravelAnvil\Runtime\Cache\CacheKey;
use Zuqongtech\LaravelAnvil\Runtime\Cache\CachePolicy;
use Zuqongtech\LaravelAnvil\Runtime\Cache\CacheStamps;
use Zuqongtech\LaravelAnvil\Runtime\Cache\QueryCache;
use Zuqongtech\LaravelAnvil\Support\GenerationOrchestrator;

/**
 * Deliberately NOT final.
 *
 * registerGenerators(), registerFrontend() and registerDocsRoutes() are
 * protected because they are extension points — a consumer who wants
 * different docs middleware, a different route prefix or an extra binding
 * subclasses this provider and overrides one of them. Sealing the class
 * would take those away and break every such consumer on upgrade, which is
 * not a trade a published package should make to satisfy a linter rule.
 *
 * If this is ever sealed, those three methods become private in the same
 * change and it goes in the upgrade notes as a breaking change.
 *
 * @psalm-suppress ClassMustBeFinal
 */
class LaravelAnvilServiceProvider extends ServiceProvider
{
    /**
     * Every Artisan command the package registers.
     *
     * Two families: commands that WRITE code, and commands that only INSPECT.
     * The inspection pair is what makes the writers safe to run repeatedly —
     * anvil:doctor reports schema shapes that break codegen before they do, and
     * anvil:diff reports drift between the database and what was last generated.
     *
     * anvil:forge:docs-sync is a third kind: it reports drift between the database-derived
     * spec and the payload code a developer hand-edited afterwards, and can close it.
     *
     * @var list<class-string<Command>>
     */
    private const array COMMANDS = [
        // ── Generation ──────────────────────────────────────────────────────
        ForgeAppScaffold::class,   // anvil:forge:app-scaffold
        ForgeOpenApi::class,       // anvil:forge:api
        ForgeOpenApiDocs::class,   // anvil:forge:apidocs
        ForgeWebApp::class,        // anvil:forge:webapp
        ForgeAuth::class,          // anvil:forge:auth
        ForgeClient::class,        // anvil:forge:client

        // Writes the MD3 token stylesheets and the Blade primitives every
        // generated view composes. It is generation, not installation, which
        // is why it is a command of its own rather than a flag on
        // anvil:frontend — that command deliberately keeps dependency
        // installation out of generation runs.
        //
        // ORDERING: must run BEFORE anvil:forge:webapp. Generated views
        // reference <x-field> and <x-button>; without them Blade throws at
        // render time, not generation time, so a run that skipped this step
        // still reports success. FrontendScaffold is the guard.
        //
        // NAME: the only generation command still on the hyphenated
        // spelling, rather than the forge: namespace every other one uses.
        // Moving it is a breaking change for anyone already scripting it, so
        // it is deliberate debt rather than an oversight.
        ForgeDesignSystem::class,  // anvil:forge-design-system

        // ── Inspection ──────────────────────────────────────────────────────
        DiffCommand::class,        // anvil:diff
        DoctorCommand::class,      // anvil:doctor

        // Grouped with inspection because that is what it does — it reports
        // drift and can close it. Its registered name sits under forge:,
        // which reads as generation; the name is the part that is wrong.
        DocsSyncCommand::class,    // anvil:forge:docs-sync

        // ── Installation helpers ────────────────────────────────────────────
        InstallSwaggerUi::class,   // anvil:install:swagger-ui

        // Detects and installs the frontend DEPENDENCIES the web scaffold
        // expects — Livewire, Tailwind, the asset config. It writes no
        // application source and generates no views, so it belongs with the
        // installers, not the generation family.
        //
        // It does NOT scaffold the design system. See registerFrontend().
        FrontendCommand::class,    // anvil:frontend

        PolishCommand::class,      // anvil:polish
        ForgeGraphQL::class,       // anvil:forge:graphql
    ];

    /**
     * The generator pipeline. Order is authoritative.
     *
     * @var list<class-string>
     */
    private const array GENERATORS = [
        // Core per-model artifacts
        ControllerGenerator::class,         // --controllers (non-API)
        ResourceGenerator::class,           // --resources   (unversioned)
        ObserverGenerator::class,           // --observers
        PolicyGenerator::class,             // --policies
        FormRequestGenerator::class,        // --form-requests (unversioned)
        ServiceGenerator::class,            // --services / --api  (SHARED across versions)
        RepositoryGenerator::class,         // --repositories (auto-registers its provider)
        GateGenerator::class,               // --gates
        FactoryGenerator::class,            // --factories
        SeederGenerator::class,             // --seeders
        MigrationGenerator::class,          // --migrations

        // Domain events — the listener generator MUST follow the event generator:
        // generated listeners type-hint App\Events\* classes, so the events have
        // to exist on disk by the time Laravel's listener discovery runs.
        EventGenerator::class,              // --events
        ListenerGenerator::class,           // --listeners

        TestGenerator::class,               // --tests / --api

        // Routes (unversioned append + versioned file)
        ApiRouteGenerator::class,           // --api-routes / --api

        // ── Versioned JSON API scaffold (--api) ─────────────────────────────
        // Infrastructure MUST precede the controllers: this generator writes the
        // provider that loads the versioned route file and registers itself in
        // bootstrap/providers.php.
        ForceJsonServiceProviderGenerator::class,

        // Requests and resources before the controller that imports them.
        // Nothing reads another generator's output — each only writes files — so
        // the ordering is for a readable run summary rather than correctness.
        // All four gate on $options->api, and anvil:forge:api sets
        // formRequests/resources to false, so the unversioned FormRequest and
        // Resource generators above never produce a competing second set.
        ApiFormRequestGenerator::class,     // Requests/Api/V{n}/{Model}/*Request
        ApiResourceGenerator::class,        // Resources/Api/V{n}/{Model}Resource
        ApiServiceGenerator::class,         // Services/Api/V{n} — opt-in subclass
        ApiControllerGenerator::class,      // Controllers/Api/V{n}/{Model}Controller

        // OpenAPI 3.1 — Root orchestrates Schema + Path and writes the root spec
        // in finalize(). Only this entry is registered; it drives the other two
        // internally, so registering them here would double their work.
        OpenApiRootGenerator::class,        // --openapi

        // Web scaffold (--web)
        //
        // ViewGenerator and LivewireComponentGenerator both emit form controls
        // through ControlResolver, with DIFFERENT binding attributes — plain
        // Blade takes value="", Livewire takes wire:model="". Because they run
        // in the same pipeline, the binding mode is a parameter of each
        // resolve() call rather than resolver state. See Frontend\BindingMode.
        WebControllerGenerator::class,
        WebRouteGenerator::class,
        ViewGenerator::class,
        LivewireComponentGenerator::class,
        EnumGenerator::class,
    ];

    #[\Override]
    public function register(): void
    {
        /*
         * The codebase reads config under two historical roots: older generators
         * use config('anvil.*'), while the OpenAPI generators, GenerationOptions
         * and the console commands use config('laravel-anvil.*'). Merging the
         * same file under BOTH keys makes every lookup resolve without touching
         * dozens of call sites.
         *
         * NOTE: mergeConfigFrom is SHALLOW. A published config/anvil.php that
         * contains an 'openapi' or 'api' key REPLACES that whole subtree — new
         * keys do not fall back to package defaults. Re-publish with --force
         * after upgrading, or add the missing keys by hand.
         *
         * This is why every anvil.openapi.sync.* key has a code-side default in
         * SyncConfig: an install whose published config predates docs-sync has no
         * 'sync' key at all, and the shallow merge will not supply one.
         *
         * The design-system keys live under the EXISTING anvil.web.frontend
         * subtree, alongside tailwind_version, which FrontendCommand already
         * reads. That is the worst case for the shallow merge: any published
         * config carrying a 'web' key replaces the whole subtree, so these
         * keys will NOT be supplied to an existing install. ControlResolver
         * therefore carries a code-side default for every key it reads,
         * exactly as SyncConfig does for anvil.openapi.sync.*.
         */
        $this->mergeConfigFrom(__DIR__.'/../config/anvil.php', 'anvil');
        $this->mergeConfigFrom(__DIR__.'/../config/anvil.php', 'laravel-anvil');

        $this->registerGenerators();
        $this->registerFrontend();
    }

    public function boot(): void
    {
        // Registered unconditionally (not gated behind runningInConsole()):
        // 'anvil::docs.show' must resolve on a normal HTTP request, since that's
        // when DocsController::render() actually calls view(). Config merging
        // above already ran in register(), so anvil.openapi.docs.enabled is
        // readable here regardless of which root it came from.
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'anvil');

        if (config('anvil.openapi.docs.enabled', false)) {
            $this->registerDocsRoutes();
        }

        // Cache invalidation is a RUNTIME concern, so it must be subscribed before
        // the console guard below. Model writes overwhelmingly happen during HTTP
        // requests; subscribing only in console meant a web request could write a
        // row and never invalidate the entry caching it, and QueryCache would keep
        // serving the stale value until its TTL expired. Console commands are the
        // one context where invalidation matters least.
        if (config('anvil.cache.enabled', true)) {
            $this->app->make(CacheInvalidationListener::class)
                ->subscribe($this->app['events']);
        }

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->commands(self::COMMANDS);

        // The README documents --tag=anvil-config; the bare 'config' tag is kept
        // so existing deploy scripts keep working.
        foreach (['anvil-config', 'config'] as $tag) {
            $this->publishes([
                __DIR__.'/../config/anvil.php' => config_path('anvil.php'),
            ], $tag);
        }

        foreach (['anvil-stubs', 'stubs'] as $tag) {
            $this->publishes([
                __DIR__.'/../stubs' => base_path('stubs/anvil'),
            ], $tag);
        }

        // Frontend stubs on their own tag as well as within anvil-stubs above.
        // Overriding one component stub is a far more common need than
        // overriding the whole stub tree, and publishing the whole tree to get
        // at one Blade primitive means inheriting every future stub change by
        // hand. StubLocator prefers whatever lands here over the package copy,
        // so no config change is needed after publishing.
        $this->publishes([
            __DIR__.'/../stubs/frontend' => base_path('stubs/anvil/frontend'),
        ], 'anvil-frontend-stubs');

        // Lets a consumer run `php artisan vendor:publish --tag=anvil-views` to
        // get an editable copy under resources/views/vendor/anvil/docs/…
        // Laravel's view finder prefers the published copy over the package's
        // own automatically, so no config change is needed after publishing —
        // config('anvil.openapi.docs.view') stays 'anvil::docs.show' either way.
        $this->publishes([
            __DIR__.'/../resources/views' => resource_path('views/vendor/anvil'),
        ], 'anvil-views');
    }

    protected function registerGenerators(): void
    {
        // The OpenAPI root generator autowires its collaborators, but they are
        // bound explicitly as singletons for clarity and reuse.
        $this->app->singleton(OpenApiSchemaGenerator::class);
        $this->app->singleton(OpenApiPathGenerator::class);
        $this->app->singleton(CachePolicy::class);
        $this->app->singleton(CacheStamps::class);
        $this->app->singleton(CacheKey::class);
        $this->app->singleton(QueryCache::class);

        foreach (self::GENERATORS as $generator) {
            $this->app->singleton($generator);
        }

        /*
         * Every binding in this provider names its abstract explicitly.
         *
         * singleton() is ($abstract, $concrete). Passing the closure as the
         * sole argument has bitten this package before: it reached
         * unset($this->instances[$abstract]) with a Closure as an array key
         * and threw "Illegal offset type" at boot, leaving nothing able to
         * resolve the binding. Later container versions can infer the
         * abstract from the closure's return type, so the one-argument form
         * works in some versions and not others — and which one a consumer
         * gets depends on their composer.lock, not on this file.
         *
         * Naming the abstract is unambiguous everywhere and costs one
         * argument. Do not "simplify" these back.
         */
        $this->app->singleton(
            GenerationOrchestrator::class,
            static function (Container $app): GenerationOrchestrator {
                $orchestrator = new GenerationOrchestrator;

                foreach (self::GENERATORS as $generator) {
                    $orchestrator->addGenerator($app->make($generator));
                }

                // Custom generators from config are appended last.
                /** @var mixed $custom */
                foreach ((array) config('anvil.custom_generators', []) as $custom) {
                    if (is_string($custom) && class_exists($custom)) {
                        $orchestrator->addGenerator($app->make($custom));
                    }
                }

                return $orchestrator;
            },
        );

        /*
         * DocsSynchronizer is deliberately NOT bound.
         *
         * It is built per invocation by SyncConfig::synchronizer($version), because
         * the spec directory it reads is fixed at construction. A singleton would be
         * pinned to whichever version was current when the container first resolved
         * it, and `anvil:forge:docs-sync --api-version=v2` would then silently reconcile
         * v1's spec — wrong output, exit code 0, no warning.
         *
         * Custom readers therefore go in config, alongside custom_generators above:
         *
         *   'openapi' => ['sync' => ['readers' => [App\Docs\DtoShapeReader::class]]]
         *
         * SyncConfig resolves them through the container, so they may take
         * constructor dependencies, and it keeps pace with the DocsSynchronizer
         * constructor so no call site has to repeat its arguments.
         */
    }

    /**
     * Frontend design-system bindings.
     *
     * Each config read below is annotated @var mixed on purpose. A static
     * analyser infers the shape of config('anvil.web.frontend') from THIS
     * package's config/anvil.php and then reports the guards as redundant —
     * but what arrives at runtime is the consumer's published copy, which may
     * predate these keys entirely (see the shallow-merge note in register()).
     * The annotation restores the truth: this is untyped data from outside.
     */
    protected function registerFrontend(): void
    {
        /*
         * ControlResolver — single authority for the column-type -> control
         * decision, in the same sense as ApiVersionProfile or KeyCase.
         * Duplicating its branching in a generator is a defect: the
         * decimal-as-string and boolean-defaults-false rules live here and
         * nowhere else.
         *
         * SAFE as a singleton, unlike DocsSynchronizer, precisely because it
         * holds no binding attribute. ViewGenerator and
         * LivewireComponentGenerator run in the same pipeline and need
         * value="" and wire:model="" respectively; each passes its
         * Frontend\BindingMode to resolve(). Had the mode been constructor
         * state, the first generator to resolve the container would have
         * fixed it for the second — a silent wrong-output bug with exit
         * code 0, which is the failure shape this codebase has already been
         * bitten by twice.
         */
        $this->app->singleton(ControlResolver::class, static function (): ControlResolver {
            /** @var mixed $config */
            $config = config('anvil.web.frontend', []);

            return ControlResolver::fromArray(is_array($config) ? $config : []);
        });

        /*
         * StubLocator — resolves a stub path through consumer overrides before
         * falling back to the package. Stateless and filesystem-only, so a
         * singleton costs nothing and saves re-reading config per column.
         */
        $this->app->singleton(StubLocator::class, static function (): StubLocator {
            /** @var mixed $configured */
            $configured = config('anvil.web.frontend.stub_path');

            return StubLocator::make(
                is_string($configured) && $configured !== '' ? $configured : null,
                base_path('stubs/anvil/frontend'),
                __DIR__.'/../stubs/frontend',
            );
        });

        /*
         * FrontendScaffold — the ordering guard.
         *
         * ViewGenerator and LivewireComponentGenerator should call missing()
         * before writing and report through GenerationReport; DoctorCommand
         * should call it as a standing check. Without it, a --web run that
         * skipped anvil:forge-design-system writes views referencing
         * components that do not exist, Blade throws at RENDER time rather
         * than generation time, and the run reports success. That is the one
         * failure mode in this subsystem that reaches production rather than
         * the developer.
         */
        $this->app->singleton(
            FrontendScaffold::class,
            static fn (): FrontendScaffold => FrontendScaffold::make(resource_path()),
        );

        /*
         * DesignSystemScaffolder is deliberately NOT bound, and deliberately
         * not imported — naming it here would be an unused import.
         *
         * Its force and dry-run flags are fixed at construction, so a
         * singleton would carry whichever flags the first caller passed —
         * the same shape as the DocsSynchronizer-pinned-to-v1 bug. It is
         * cheap to build and takes only StubLocator from the container, so
         * ForgeDesignSystem constructs it per invocation with the flags for
         * that run.
         */
    }

    /**
     * Docs routes, version-aware.
     *
     * Declaration order matters: the {version} route must come BEFORE the
     * catch-all, or `.*` swallows "v1" as a filename and DocsController::spec()
     * is handed a version segment where it expects a file.
     */
    protected function registerDocsRoutes(): void
    {
        $prefix = trim((string) config('anvil.openapi.docs.route', 'docs'), '/');
        $middleware = config('anvil.openapi.docs.middleware', ['web']);

        Route::middleware($middleware)->group(function () use ($prefix): void {
            Route::get($prefix, [DocsController::class, 'ui'])
                ->name('anvil.docs');

            Route::get($prefix.'/{version}', [DocsController::class, 'ui'])
                ->where('version', 'v?\d+')
                ->name('anvil.docs.version');

            // $file arrives as "v1/openapi.yaml" or "v1/schemas/User.yaml";
            // DocsController splits the leading version segment off.
            Route::get($prefix.'/{file}', [DocsController::class, 'spec'])
                ->where('file', '.*')
                ->name('anvil.docs.spec');
        });
    }
}
