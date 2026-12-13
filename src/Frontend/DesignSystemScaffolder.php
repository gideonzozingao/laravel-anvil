<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

use RuntimeException;

/**
 * Writes the design system into an application.
 *
 * Separate from the command so the work is testable without a console, and
 * so ViewGenerator could call it directly if the ordering guard is ever
 * promoted from a warning to an auto-repair.
 *
 * Only STATIC stubs are written here — the token stylesheets and the Blade
 * primitives. The controls/ stubs are not application files: they are
 * rendered per column by ViewGenerator and LivewireComponentGenerator
 * through ControlResolver, and publishing them would create a second copy
 * that silently diverges from the one the generators actually read.
 */
final class DesignSystemScaffolder
{
    /**
     * Stub -> destination, relative to the application's resource path.
     *
     * @var array<string, string>
     */
    private const array STYLESHEETS = [
        'anvil-tokens.css.stub' => 'css/anvil-tokens.css',
        'app.css.stub' => 'css/app.css',
    ];

    /** @var list<array{path: string, status: string, detail: string}> */
    private array $log = [];

    /** @var null|callable(string): void */
    private $onOutput = null;

    public function __construct(
        private readonly StubLocator $stubs,
        private readonly string $resourcePath,
        private readonly bool $force = false,
        private readonly bool $dryRun = false,
    ) {}

    /**
     * @param  callable(string): void  $callback
     */
    public function onOutput(callable $callback): void
    {
        $this->onOutput = $callback;
    }

    /**
     * @param  array<string, string>  $tokens  e.g. ['APP_NAME' => 'Acme']
     * @return bool false when any file failed to write
     */
    public function scaffold(array $tokens): bool
    {
        $ok = true;

        foreach (self::STYLESHEETS as $stub => $destination) {
            $ok = $this->write($stub, $destination, $tokens) && $ok;
        }

        foreach ($this->componentStubs() as $stub) {
            $name = basename($stub, '.blade.php.stub');
            $ok = $this->write(
                'components/'.$stub,
                'views/components/'.$name.'.blade.php',
                $tokens,
            ) && $ok;
        }

        return $ok;
    }

    /**
     * @return list<string>
     */
    public function componentStubs(): array
    {
        foreach ($this->stubs->roots() as $root) {
            $dir = $root.DIRECTORY_SEPARATOR.'components';

            if (! is_dir($dir)) {
                continue;
            }

            $found = glob($dir.DIRECTORY_SEPARATOR.'*.blade.php.stub') ?: [];

            if ($found !== []) {
                return array_map(basename(...), $found);
            }
        }

        throw new RuntimeException(sprintf(
            'No component stubs found. Looked for components/*.blade.php.stub in: %s',
            implode(', ', $this->stubs->roots()),
        ));
    }

    /**
     * @return list<array{path: string, status: string, detail: string}>
     */
    public function log(): array
    {
        return $this->log;
    }

    /**
     * @param  array<string, string>  $tokens
     */
    private function write(string $stub, string $destination, array $tokens): bool
    {
        $target = $this->resourcePath.DIRECTORY_SEPARATOR.$destination;

        $contents = $this->render($this->stubs->contents($stub), $tokens, $stub);

        if (is_file($target) && ! $this->force) {
            // Idempotent re-run: an unchanged file is not a skip worth
            // reporting as a conflict, and reporting it as one trains the
            // developer to pass --force reflexively.
            $existing = file_get_contents($target);

            $this->record(
                $destination,
                $existing === $contents ? 'current' : 'skipped',
                $existing === $contents
                    ? 'already up to date'
                    : 'exists and differs — pass --force to overwrite',
            );

            return true;
        }

        if ($this->dryRun) {
            $this->record($destination, 'would write', sprintf('%d bytes', strlen($contents)));

            return true;
        }

        $directory = dirname($target);

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            $this->record($destination, 'failed', "could not create {$directory}");

            return false;
        }

        if (@file_put_contents($target, $contents) === false) {
            $this->record($destination, 'failed', 'could not write file');

            return false;
        }

        $this->record($destination, is_file($target) ? 'written' : 'written', sprintf('%d bytes', strlen($contents)));

        return true;
    }

    /**
     * Resolve %TOKEN% placeholders.
     *
     * Throws on an unresolved token rather than writing it through, matching
     * TokenMap::render()'s contract. A %TOKEN% left in a stylesheet is not a
     * cosmetic defect: it is invalid CSS, and the browser discards the whole
     * declaration silently.
     *
     * strtr() is single-pass, so a token whose VALUE contains another token's
     * delimiter cannot cascade.
     *
     * @param  array<string, string>  $tokens
     */
    private function render(string $contents, array $tokens, string $stub): string
    {
        $map = [];

        foreach ($tokens as $key => $value) {
            $map['%'.$key.'%'] = $value;
        }

        $rendered = strtr($contents, $map);

        if (preg_match_all('/%[A-Z][A-Z0-9_]*%/', $rendered, $matches) > 0) {
            $unresolved = array_values(array_unique($matches[0]));

            throw new RuntimeException(sprintf(
                'Unresolved token%s %s in stub [%s].',
                count($unresolved) === 1 ? '' : 's',
                implode(', ', $unresolved),
                $stub,
            ));
        }

        return $rendered;
    }

    private function record(string $path, string $status, string $detail): void
    {
        $this->log[] = ['path' => $path, 'status' => $status, 'detail' => $detail];

        if ($this->onOutput !== null) {
            ($this->onOutput)(sprintf('%-11s %s — %s', $status, $path, $detail));
        }
    }
}
