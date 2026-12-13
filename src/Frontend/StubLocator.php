<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

use RuntimeException;

/**
 * Resolves a frontend stub path, preferring a consumer's published copy.
 *
 * The lookup order mirrors Laravel's own view finder, so publishing with
 * `--tag=anvil-stubs` is enough to override a stub and nothing in config has
 * to change afterwards:
 *
 *   1. config('anvil.frontend.stub_path')   explicit override
 *   2. base_path('stubs/anvil/frontend')    the published copy
 *   3. the package's own stubs/frontend     fallback
 *
 * A missing stub throws rather than writing an empty file. A control stub is
 * selected per column, so a typo in the `controls` config map would otherwise
 * surface as a silently blank form field.
 */
final readonly class StubLocator
{
    /**
     * @param  list<string>  $roots  searched in order
     */
    public function __construct(private array $roots) {}

    /**
     * @param  string|null  $configured  config('anvil.frontend.stub_path')
     * @param  string  $published  base_path('stubs/anvil/frontend')
     * @param  string  $package  the package's own stubs/frontend
     */
    public static function make(?string $configured, string $published, string $package): self
    {
        return new self(array_values(array_filter([
            $configured !== null && $configured !== '' ? rtrim($configured, '/\\') : null,
            rtrim($published, '/\\'),
            rtrim($package, '/\\'),
        ])));
    }

    /**
     * @param  string  $relative  e.g. 'controls/decimal.blade.php.stub'
     */
    public function path(string $relative): string
    {
        $relative = ltrim($relative, '/\\');

        foreach ($this->roots as $root) {
            $candidate = $root.DIRECTORY_SEPARATOR.$relative;

            if (is_file($candidate)) {
                return $candidate;
            }
        }

        throw new RuntimeException(sprintf(
            'Frontend stub [%s] not found. Looked in: %s',
            $relative,
            implode(', ', $this->roots),
        ));
    }

    public function contents(string $relative): string
    {
        $path = $this->path($relative);
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw new RuntimeException("Frontend stub [{$path}] could not be read.");
        }

        return $contents;
    }

    public function has(string $relative): bool
    {
        $relative = ltrim($relative, '/\\');

        foreach ($this->roots as $root) {
            if (is_file($root.DIRECTORY_SEPARATOR.$relative)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function roots(): array
    {
        return $this->roots;
    }
}
