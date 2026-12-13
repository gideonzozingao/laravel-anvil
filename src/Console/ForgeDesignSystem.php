<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Zuqongtech\LaravelAnvil\Frontend\DesignSystemScaffolder;
use Zuqongtech\LaravelAnvil\Frontend\FrontendScaffold;
use Zuqongtech\LaravelAnvil\Frontend\StubLocator;

/**
 * Write the Material Design 3 design system into the application.
 *
 * This is GENERATION, which is why it is not a flag on anvil:frontend —
 * that command installs dependencies and deliberately keeps installation
 * separate from generation runs.
 *
 * Ordering on a fresh project:
 *
 *     php artisan anvil:frontend --install --stack=livewire
 *     php artisan anvil:forge-design-system
 *     php artisan anvil:forge:webapp --stack=livewire
 *     npm run build
 *
 * The middle step is not optional. Generated views compose <x-field> and
 * <x-button>; without them Blade throws at RENDER time, not generation
 * time, so a run that skipped it still reports success and the breakage
 * reaches whoever opens the page.
 *
 * `--check` is read-only and exits non-zero when anything is missing, which
 * makes it usable as a CI guard alongside `anvil:frontend --check`.
 */
final class ForgeDesignSystem extends Command
{
    protected $description = 'Generate the Material Design 3 token stylesheets and Blade primitives';

    protected $signature = 'anvil:forge-design-system
        {--check : Report what is present and exit without writing anything}
        {--force : Overwrite files that already exist}
        {--dry-run : Show what would be written without writing it}
        {--app-name= : Name written into the stylesheet headers (defaults to config("app.name"))}
        {--accent=Steel blue : Human label for the accent ramp, written into the token file comments}';

    public function handle(
        StubLocator $stubs,
        FrontendScaffold $scaffold,
    ): int {
        $this->components->info('Anvil — design system');

        if ((bool) $this->option('check')) {
            return $this->check($scaffold);
        }

        if (($guard = $this->guardTailwindVersion()) !== null) {
            return $guard;
        }

        $scaffolder = new DesignSystemScaffolder(
            stubs: $stubs,
            resourcePath: resource_path(),
            force: (bool) $this->option('force'),
            dryRun: (bool) $this->option('dry-run'),
        );

        try {
            $ok = $scaffolder->scaffold($this->tokens());
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->renderLog($scaffolder->log());

        if (! $ok) {
            $this->components->error('Design system generation did not complete.');

            return self::FAILURE;
        }

        return $this->reportSuccess($scaffolder->log(), $scaffold);
    }

    /**
     * Read-only gate for CI.
     *
     * @psalm-return 0|1
     */
    private function check(FrontendScaffold $scaffold): int
    {
        $missing = $scaffold->missing();

        if ($missing === []) {
            $this->components->info($scaffold->message());

            return self::SUCCESS;
        }

        $this->components->warn($scaffold->message());
        $this->line('  Run <fg=yellow>php artisan anvil:forge-design-system</> to generate them.');

        return self::FAILURE;
    }

    /**
     * The token stubs are Tailwind 4 only.
     *
     * @theme , @utility and @source are v4 at-rules. Under v3 PostCSS drops
     * them as unrecognised — no error, exit code 0, and a stylesheet with no
     * design tokens in it. Refusing here is the only way the developer finds
     * out before the browser does.
     *
     * @psalm-return 1|null
     */
    private function guardTailwindVersion(): ?int
    {
        $version = (int) config('anvil.web.frontend.tailwind_version', 4);

        if ($version >= 4) {
            return null;
        }

        $this->components->error("Tailwind {$version} is configured, and these stubs require Tailwind 4.");
        $this->line('  @theme, @utility and @source are v4 syntax. Under v3 PostCSS drops them');
        $this->line('  silently, producing a stylesheet with no design tokens and no error.');
        $this->newLine();
        $this->line('  Either upgrade:  <fg=yellow>php artisan anvil:frontend --install --tailwind-version=4</>');
        $this->line('  or set <fg=yellow>anvil.web.frontend.tailwind_version</> to 4 if the project is already on v4.');

        return self::FAILURE;
    }

    /**
     * @return string[]
     *
     * @psalm-return array{APP_NAME: string, ACCENT_NAME: string}
     */
    private function tokens(): array
    {
        $appName = $this->option('app-name');

        return [
            'APP_NAME' => is_string($appName) && $appName !== ''
                ? $appName
                : (string) config('app.name', 'Application'),
            'ACCENT_NAME' => (string) $this->option('accent'),
        ];
    }

    /**
     * @param  list<array{path: string, status: string, detail: string}>  $log
     */
    private function renderLog(array $log): void
    {
        $this->newLine();

        foreach ($log as $entry) {
            $colour = match ($entry['status']) {
                'written' => 'green',
                'current' => 'gray',
                'skipped' => 'yellow',
                'would write' => 'cyan',
                'failed' => 'red',
                default => 'gray',
            };

            $this->line(sprintf(
                '  <fg=%s>%-11s</> %s <fg=gray>%s</>',
                $colour,
                $entry['status'],
                str_pad($entry['path'], 44),
                $entry['detail'],
            ));
        }

        $this->newLine();
    }

    /**
     * @param  list<array{path: string, status: string, detail: string}>  $log
     *
     * @psalm-return 0|1
     */
    private function reportSuccess(array $log, FrontendScaffold $scaffold): int
    {
        $skipped = array_filter($log, static fn (array $e): bool => $e['status'] === 'skipped');

        if ((bool) $this->option('dry-run')) {
            $this->components->info('Dry run — nothing written.');

            return self::SUCCESS;
        }

        if ($skipped !== []) {
            $this->components->warn(sprintf(
                '%d file(s) already existed and differ. Pass --force to overwrite.',
                count($skipped),
            ));
        }

        // Re-check from disk rather than trusting the write log: a file the
        // run skipped still counts as present, and a component the developer
        // deleted earlier would otherwise go unreported until render time.
        if (($missing = $scaffold->missing()) !== []) {
            $this->components->warn($scaffold->message());

            return self::FAILURE;
        }

        $this->components->info('Design system ready.');
        $this->line('  Next: <fg=yellow>php artisan anvil:forge:webapp</>, then <fg=yellow>npm run build</>.');

        return self::SUCCESS;
    }
}
