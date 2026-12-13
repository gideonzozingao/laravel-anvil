<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the quality tools over generated code.
 *
 * Anvil knows exactly which files it wrote — that is what the manifest records —
 * so the tools can be scoped to those files instead of the whole application. On a
 * large codebase that is the difference between a two-second check after each
 * generation and a two-minute one nobody runs.
 *
 * Nothing here is a dependency: each tool is used if it is installed and skipped
 * with an explanation if it is not.
 *
 * ONE IMPORTANT INTERACTION. Pint and Rector rewrite files, which changes the body
 * hash PreserveRegions stamps into the header. Left alone, every generated file
 * would then read as hand-edited and the next --force would refuse to touch it.
 * Callers must re-stamp what these tools modify; PolishCommand does.
 *
 * Because re-stamping depends on knowing which files changed, "changed" is
 * computed by comparing file hashes before and after a fixing run. It is never
 * scraped from tool output, whose format differs across versions and which can
 * omit files entirely.
 */
final class QualityRunner
{
    public const string PINT = 'pint';

    public const string RECTOR = 'rector';

    public const string PHPSTAN = 'phpstan';

    /** @var array<string, string|null> */
    private array $resolved = [];

    /**
     * @param  int  $timeout  seconds; Rector on a large codebase is not fast
     */
    public function __construct(
        private readonly int $timeout = 300,
    ) {}

    /**
     * The binary for a tool, or null when it is not installed.
     */
    public function binary(string $tool): ?string
    {
        if (array_key_exists($tool, $this->resolved)) {
            return $this->resolved[$tool];
        }

        // On Windows the extensionless file is a shell shim that cannot be
        // executed directly; the .bat is the runnable one.
        $candidates = PHP_OS_FAMILY === 'Windows'
            ? [base_path("vendor/bin/{$tool}.bat"), base_path("vendor/bin/{$tool}")]
            : [base_path("vendor/bin/{$tool}")];

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $this->resolved[$tool] = $candidate;
            }
        }

        // Fall back to PATH — some teams install these globally.
        $which = new Process([PHP_OS_FAMILY === 'Windows' ? 'where' : 'which', $tool]);
        $which->run();

        if (! $which->isSuccessful()) {
            return $this->resolved[$tool] = null;
        }

        // `where` returns CRLF-separated lines and may list several matches.
        $lines = preg_split('/\R/', trim($which->getOutput())) ?: [];
        $first = trim((string) ($lines[0] ?? ''));

        return $this->resolved[$tool] = $first !== '' ? $first : null;
    }

    public function available(string $tool): bool
    {
        return $this->binary($tool) !== null;
    }

    /**
     * @return bool[]
     *
     * @psalm-return array{pint: bool, rector: bool, phpstan: bool}
     */
    public function availability(): array
    {
        return [
            self::PINT => $this->available(self::PINT),
            self::RECTOR => $this->available(self::RECTOR),
            self::PHPSTAN => $this->available(self::PHPSTAN),
        ];
    }

    /**
     * @psalm-return non-falsy-string
     */
    public static function installHint(string $tool): string
    {
        return match ($tool) {
            self::PINT => 'composer require laravel/pint --dev',
            self::RECTOR => 'composer require rector/rector driftingly/rector-laravel --dev',
            self::PHPSTAN => 'composer require larastan/larastan --dev',
            default => "composer require {$tool} --dev",
        };
    }

    // -----------------------------------------------------------------------
    // Running
    // -----------------------------------------------------------------------

    /**
     * @param  list<string>  $paths  absolute paths (files or directories)
     * @param  bool  $fix  false = report only
     * @return (bool|int|string|string[])[]
     *
     * @psalm-return array{tool: string, ran: bool, ok: bool, exit: int, output: string, changed: list<string>, reason: string}|array{tool: string, ran: true, ok: bool, exit: int<0, max>, output: string, changed: list<string>}
     */
    public function run(string $tool, array $paths, bool $fix = true, ?callable $onProgress = null): array
    {
        $binary = $this->binary($tool);

        if ($binary === null) {
            return $this->skipped($tool, 'not installed — '.self::installHint($tool));
        }

        $paths = $this->existing($paths);

        if ($paths === []) {
            return $this->skipped($tool, 'nothing to check');
        }

        // PHPStan never writes, and a report-only run changes nothing, so only a
        // fixing Pint/Rector run needs a before/after comparison.
        $writes = $fix && $tool !== self::PHPSTAN;
        $before = $writes ? $this->snapshot($paths) : [];

        $output = '';
        $exit = 0;

        try {
            // Long path lists blow past the command-line limit; chunk them.
            foreach (array_chunk($paths, 200) as $chunk) {
                $process = new Process(
                    $this->command($tool, $binary, $chunk, $fix),
                    base_path(),
                    ['COLUMNS' => '120'],
                    null,
                    $this->timeout,
                );

                $process->run(function (string $type, string $buffer) use ($onProgress): void {
                    if ($onProgress !== null) {
                        $onProgress($buffer);
                    }
                });

                $output .= $process->getOutput().$process->getErrorOutput();
                $exit = max($exit, $process->getExitCode() ?? 1);
            }
        } catch (ProcessTimedOutException) {
            // Files may already have been rewritten before the timeout, so the
            // changed list below still has to be computed.
            $output .= "\n{$tool} timed out after {$this->timeout}s. Raise anvil.quality.timeout or narrow --paths.";
            $exit = max($exit, 124);
        }

        $changed = $writes
            ? $this->diffSnapshot($before)
            : $this->parseChanged($tool, $output);

        return [
            'tool' => $tool,
            'ran' => true,
            'ok' => $exit === 0,
            'exit' => $exit,
            'output' => trim($output),
            'changed' => $changed,
        ];
    }

    /**
     * @return (array|bool|int|string)[]
     *
     * @psalm-return array{tool: string, ran: false, ok: true, exit: 0, output: '', changed: array<never, never>, reason: string}
     */
    private function skipped(string $tool, string $reason): array
    {
        return [
            'tool' => $tool,
            'ran' => false,
            'ok' => true,
            'exit' => 0,
            'output' => '',
            'changed' => [],
            'reason' => $reason,
        ];
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function command(string $tool, string $binary, array $paths, bool $fix): array
    {
        return match ($tool) {
            // Pint fixes by default; --test only reports.
            self::PINT => array_merge(
                $this->launcher($binary),
                ['--no-interaction'],
                $fix ? [] : ['--test'],
                $paths,
            ),

            // Rector needs paths after `process`; --dry-run reports only.
            self::RECTOR => array_merge(
                $this->launcher($binary),
                ['process'],
                $paths,
                ['--no-progress-bar', '--no-diffs'],
                $fix ? [] : ['--dry-run'],
            ),

            // PHPStan never writes; the fix flag is meaningless for it.
            self::PHPSTAN => array_merge(
                $this->launcher($binary),
                ['analyse', '--no-progress', '--no-interaction'],
                $paths,
            ),

            default => array_merge($this->launcher($binary), $paths),
        };
    }

    /**
     * How to invoke a binary. Project-local PHP tools are run with the same PHP
     * that is running Artisan, not whatever `php` a shebang resolves to — the two
     * can differ, and a tool built for 8.5 failing under a stray 8.2 is a
     * confusing way to lose an afternoon. Windows .bat files and global binaries
     * are run as they are.
     *
     * @return string[]
     *
     * @psalm-return list{non-falsy-string, non-empty-string}|list{string}
     */
    private function launcher(string $binary): array
    {
        $local = str_starts_with($binary, base_path('vendor/bin'));

        if ($local && PHP_OS_FAMILY !== 'Windows') {
            return [(new PhpExecutableFinder)->find(false) ?: 'php', $binary];
        }

        return [$binary];
    }

    // -----------------------------------------------------------------------
    // Change detection
    // -----------------------------------------------------------------------

    /**
     * Hash every PHP file under the given paths.
     *
     * @param  list<string>  $paths
     * @return string[] path => md5
     *
     * @psalm-return array<string, non-falsy-string>
     */
    private function snapshot(array $paths): array
    {
        $hashes = [];

        foreach ($paths as $path) {
            foreach ($this->phpFiles($path) as $file) {
                $hash = @md5_file($file);

                if ($hash !== false) {
                    $hashes[$file] = $hash;
                }
            }
        }

        return $hashes;
    }

    /**
     * @param  array<string, string>  $before
     * @return string[]
     *
     * @psalm-return list<non-empty-string>
     */
    private function diffSnapshot(array $before): array
    {
        $changed = [];

        foreach ($before as $file => $hash) {
            if (is_file($file) && @md5_file($file) !== $hash) {
                $changed[] = $file;
            }
        }

        return $changed;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $path): array
    {
        if (is_file($path)) {
            return str_ends_with($path, '.php') ? [$path] : [];
        }

        if (! is_dir($path)) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Which files a tool reported, for report-only runs. Best effort — the
     * formats are not stable across versions — so this drives the "N file(s)
     * affected" summary and nothing that writes to disk.
     *
     * @return string[]
     *
     * @psalm-return list<non-empty-string>
     */
    private function parseChanged(string $tool, string $output): array
    {
        $changed = [];

        if ($tool === self::PINT) {
            // "  ⨯ app/Models/User.php"
            preg_match_all('/^\s*(?:FIXED|✓|⨯)?\s*([\w\/\\\\.\-]+\.php)/mi', $output, $matches);
            $changed = $matches[1] ?? [];
        }

        if ($tool === self::RECTOR) {
            // "1) app/Models/User.php:12"
            preg_match_all('/^\s*\d+\)\s+([\w\/\\\\.\-]+\.php)/mi', $output, $matches);
            $changed = $matches[1] ?? [];
        }

        $changed = array_values(array_unique(array_map(
            static fn (string $path): string => preg_match('#^(/|[A-Za-z]:[\\\\/])#', $path) === 1
                ? $path
                : base_path($path),
            $changed,
        )));

        return array_values(array_filter($changed, is_file(...)));
    }

    /**
     * @param  list<string>  $paths
     * @return string[]
     *
     * @psalm-return list<non-empty-string>
     */
    private function existing(array $paths): array
    {
        return array_values(array_unique(array_filter(
            $paths,
            file_exists(...),
        )));
    }

    // -----------------------------------------------------------------------
    // Re-stamping
    // -----------------------------------------------------------------------

    /**
     * Restore the provenance hash on files a formatter rewrote.
     *
     * Without this, Pint reindenting a generated model makes it read as
     * hand-edited, and the next `--force` skips it with "edited since
     * generation" — the tool silently stops maintaining its own output.
     *
     * @param  list<string>  $paths
     * @return string[] the files re-stamped
     *
     * @psalm-return list<non-empty-string>
     */
    public function restamp(array $paths, string $version = 'dev'): array
    {
        $restamped = [];

        foreach ($paths as $path) {
            if (! is_file($path)) {
                continue;
            }

            $contents = (string) file_get_contents($path);

            // Only files Anvil stamped in the first place; a hand-written file
            // that Pint touched is none of our business.
            if (! PreserveRegions::isStamped($contents)) {
                continue;
            }

            $body = PreserveRegions::withoutHeader($contents);

            if (file_put_contents($path, PreserveRegions::stamp($body, $path, $version)) !== false) {
                $restamped[] = $path;
            }
        }

        return $restamped;
    }
}
