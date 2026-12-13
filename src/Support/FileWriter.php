<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

use Illuminate\Filesystem\Filesystem;
use InvalidArgumentException;
use Zuqongtech\LaravelAnvil\Support\Merge\MergeOptOuts;

final class FileWriter
{
    /**
     * Infix of the copies made by backup(). MergeOptOuts::DEFAULTS must match
     * it — FileWriterTest fails if the two drift apart.
     */
    public const string BACKUP_INFIX = '.backup.';

    protected Filesystem $files;

    protected string $basePath;

    protected MergeOptOuts $optOuts;

    public function __construct(?string $basePath = null, protected bool $dryRun = false, ?MergeOptOuts $optOuts = null)
    {
        $this->files = new Filesystem;
        $this->basePath = $basePath ?? base_path();
        $this->optOuts = $optOuts ?? MergeOptOuts::defaults();
    }

    /**
     * Write model to file
     *
     * @psalm-return array<string, mixed>
     */
    public function writeModel(string $content, string $namespace, string $modelName, string $targetPath): array
    {
        $filePath = $this->getFilePath($namespace, $modelName, $targetPath);

        $result = [
            'path' => $filePath,
            'relative_path' => $this->relativePath($filePath),
            'existed' => $this->files->exists($filePath),
            'written' => false,
            'dry_run' => $this->dryRun,
            'merge_bypass' => $this->optOuts->reason($this->relativePath($filePath)),
        ];

        if ($this->dryRun) {
            $result['message'] = 'Dry run - file not written';

            return $result;
        }

        return $this->persist($filePath, $content, $result, 'Model');
    }

    /**
     * Get file path for model
     *
     * @psalm-return non-falsy-string
     */
    protected function getFilePath(string $namespace, string $modelName, string $targetPath): string
    {
        $namespacePath = Helpers::namespaceToPath($namespace, $targetPath);
        $fullPath = $this->basePath.'/'.$targetPath.'/'.$namespacePath;

        return $fullPath.'/'.$modelName.'.php';
    }

    /**
     * Check if model file exists
     */
    public function modelExists(string $namespace, string $modelName, string $targetPath): bool
    {
        $filePath = $this->getFilePath($namespace, $modelName, $targetPath);

        return $this->files->exists($filePath);
    }

    /**
     * Backup existing model
     */
    public function backupModel(string $namespace, string $modelName, string $targetPath): ?string
    {
        return $this->backupFile($this->getFilePath($namespace, $modelName, $targetPath));
    }

    /**
     * The path relative to the project, forward slashes, no leading separator.
     *
     * This string is the key blobs are stored under, so it has to be identical
     * on every machine: no drive letters, no checkout directory, no backslashes.
     *
     * @throws InvalidArgumentException when the path is outside the project
     */
    public function relativePath(string $absolutePath): string
    {
        $base = rtrim(str_replace('\\', '/', $this->basePath), '/').'/';
        $path = str_replace('\\', '/', $absolutePath);

        if (! str_starts_with($path, $base)) {
            throw new InvalidArgumentException("Path [{$absolutePath}] is outside the project [{$this->basePath}].");
        }

        return substr($path, strlen($base));
    }

    /**
     * @throws InvalidArgumentException on `..` segments, which could write
     *                                  outside the project
     */
    private function cleanRelative(string $relativePath): string
    {
        $relative = MergeOptOuts::normalise($relativePath);

        throw_if($relative === '' || in_array('..', explode('/', $relative), true), InvalidArgumentException::class, "Refusing to write an unsafe path: [{$relativePath}].");

        return $relative;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return (bool|int|mixed|string)[]
     *
     * @psalm-return array{written: bool, bytes: bool|int, message: non-falsy-string, ...<string, mixed>}
     */
    private function persist(string $filePath, string $content, array $result, string $label): array
    {
        $directory = dirname($filePath);

        // Ensure directory exists
        if (! $this->files->isDirectory($directory)) {
            $this->files->makeDirectory($directory, 0755, true);
        }

        // Write file
        $written = $this->files->put($filePath, $content);
        $result['written'] = $written !== false;
        $result['bytes'] = $written;

        $result['message'] = $result['existed'] ? "{$label} overwritten" : "{$label} created";

        return $result;
    }

    /**
     * Copy a file aside. On a dry run nothing is copied, but the path that
     * would have been used is still returned so it can be reported; before this,
     * `--dry-run --backup` left real .backup files behind.
     *
     *
     * @psalm-return non-falsy-string|null
     */
    private function backupFile(string $filePath): ?string
    {
        if (! $this->files->exists($filePath)) {
            return null;
        }

        $backupPath = $filePath.self::BACKUP_INFIX.date('YmdHis');

        if (! $this->dryRun) {
            $this->files->copy($filePath, $backupPath);
        }

        return $backupPath;
    }
}
