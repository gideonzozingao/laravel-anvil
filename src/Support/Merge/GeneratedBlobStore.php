<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;

/**
 * Keeps a copy of exactly what Anvil last wrote for each file.
 *
 * A three-way merge needs three inputs, and the one nobody has is the *base*:
 * what the generator produced before the developer edited it. A provenance
 * hash can tell you a file was edited; it cannot tell you what it looked like
 * beforehand, so it cannot drive a merge. This store closes that gap.
 *
 * Blobs mirror the project's own directory structure under the store root, so
 * `app/Models/Post.php` lives at `<root>/app/Models/Post.php`. That costs a
 * little disk and buys a store you can read with `cat` and diff with `diff`
 * when a merge does something surprising.
 *
 * KEYS MUST BE PROJECT-RELATIVE. A key built from an absolute path mirrors the
 * developer's home directory into the store, and a teammate with a different
 * checkout path then has no matching blobs and silently loses their merge base.
 * Callers convert with the project base path before calling in.
 *
 * COMMIT THE STORE. Without it in version control, CI and every teammate fall
 * back to "no base, no merge". Keep the root outside directories that deploys
 * or `git clean` wipe.
 *
 * WHAT GOES IN. Generator output only, formatted to match what lands on disk
 * (see the polish interaction in the merge design notes). Never merged output:
 * storing a merge result makes the developer's edits part of the base, and the
 * next merge quietly degrades to an overwrite.
 */
final readonly class GeneratedBlobStore
{
    public function __construct(
        private Filesystem $files,
        private string $root,
    ) {}

    public function has(string $relativePath): bool
    {
        return $this->files->isFile($this->path($relativePath));
    }

    /**
     * The last generated contents, or null when this file has never been
     * generated — in which case there is no base and no merge is possible.
     */
    public function get(string $relativePath): ?string
    {
        $path = $this->path($relativePath);

        return $this->files->isFile($path)
            ? $this->files->get($path)
            : null;
    }

    public function put(string $relativePath, string $contents): void
    {
        $path = $this->path($relativePath);

        $this->files->ensureDirectoryExists(dirname($path));
        $this->protectLineEndings();

        // replace() writes to a temp file and renames, so a crash mid-write
        // cannot leave a truncated base that every later merge trusts.
        $this->files->replace($path, $contents);
    }

    public function forget(string $relativePath): void
    {
        $path = $this->path($relativePath);

        if ($this->files->isFile($path)) {
            $this->files->delete($path);
        }
    }

    /**
     * Every stored key, as forward-slash project-relative paths. Backs
     * `anvil:merge --status`, orphan detection and blob refresh after polish.
     *
     * @return list<string>
     */
    public function paths(): array
    {
        if (! $this->files->isDirectory($this->root)) {
            return [];
        }

        $root = rtrim(str_replace('\\', '/', $this->root), '/').'/';
        $keys = [];

        foreach ($this->files->allFiles($this->root, true) as $file) {
            if ($file->getFilename() === '.gitattributes') {
                continue;
            }

            $keys[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root));
        }

        sort($keys);

        return $keys;
    }

    /**
     * Drop every blob. Regeneration after this behaves as it did before merge
     * existed: no base, so no merge, so hand edits block an overwrite.
     */
    public function flush(): void
    {
        if ($this->files->isDirectory($this->root)) {
            $this->files->deleteDirectory($this->root);
        }
    }

    /**
     * @psalm-return non-empty-string
     */
    public function path(string $relativePath): string
    {
        return $this->root.DIRECTORY_SEPARATOR.$this->normalise($relativePath);
    }

    /**
     * Reject anything that would escape the store root. The relative path
     * reaching this class comes from a generator rather than from user input,
     * but a generator assembling a path from a table name is close enough to
     * user input to be worth checking.
     *
     * Checks path segments, not substrings: a bare `..`, `a/..` and `..\x` all
     * escape, and a substring test for `../` catches only some of them.
     *
     * @psalm-return non-empty-string
     */
    private function normalise(string $relativePath): string
    {
        $unsafe = static fn (): InvalidArgumentException => new InvalidArgumentException(
            "Refusing to store a blob for an unsafe path: [{$relativePath}].",
        );

        $slashed = str_replace('\\', '/', $relativePath);

        if (str_contains($slashed, "\0") || preg_match('#^[A-Za-z]:#', $slashed) === 1) {
            throw $unsafe();
        }

        $segments = [];

        foreach (explode('/', $slashed) as $segment) {
            if ($segment === '..') {
                throw $unsafe();
            }

            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        if ($segments === []) {
            throw $unsafe();
        }

        return implode('/', $segments);
    }

    /**
     * Blobs are compared byte for byte. Git's autocrlf on a Windows checkout
     * would rewrite them to CRLF and make every file look wholly changed, so
     * tell git to leave the store alone.
     */
    private function protectLineEndings(): void
    {
        $attributes = $this->root.DIRECTORY_SEPARATOR.'.gitattributes';

        if (! $this->files->exists($attributes)) {
            $this->files->put($attributes, "* -text\n");
        }
    }
}
