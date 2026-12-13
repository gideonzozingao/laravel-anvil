<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

/**
 * The outcome of a three-way merge.
 *
 * `$contents` is always usable output: when conflicts are present it contains
 * conflict markers, so callers may write it verbatim and let the developer
 * resolve, or refuse to write and report instead. That choice belongs to the
 * caller, not here.
 *
 * The one exception is `$orphaned`. Those are keep regions the generator no
 * longer has; their bodies are NOT in `$contents`, so writing it would lose the
 * developer's code. A result with orphans is never safe to write.
 */
final readonly class MergeResult
{
    /**
     * @param  list<int>  $conflictLines  1-indexed line numbers of the opening
     *                                    marker of each conflict in $contents
     * @param  array<string, string>  $orphaned  keep regions the generator dropped,
     *                                           region name => the developer's body
     */
    public function __construct(
        public string $contents,
        public array $conflictLines = [],
        public bool $degraded = false,
        public array $orphaned = [],
    ) {}

    public static function clean(string $contents): self
    {
        return new self($contents);
    }

    public function hasConflicts(): bool
    {
        return $this->conflictLines !== [];
    }

    /**
     * @psalm-return int<0, max>
     */
    public function conflictCount(): int
    {
        return count($this->conflictLines);
    }

    /**
     * True when the inputs exceeded the size limit and the whole file was
     * emitted as a single conflict rather than merged line by line.
     */
    public function isDegraded(): bool
    {
        return $this->degraded;
    }

    public function hasOrphans(): bool
    {
        return $this->orphaned !== [];
    }

    /**
     * Safe to write without asking: no conflict markers and nothing lost.
     */
    public function isClean(): bool
    {
        return ! $this->hasConflicts() && ! $this->hasOrphans();
    }
}
