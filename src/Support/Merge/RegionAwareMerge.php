<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

use Zuqongtech\LaravelAnvil\Support\PreserveRegions;

/**
 * Makes keep regions win over the merge engine, unconditionally.
 *
 * The two mechanisms promise different things. Keep regions are a guarantee;
 * merge is best effort. So regions are taken out of the picture before the
 * engine runs and put back afterwards:
 *
 *   1. Read the region names and bodies from LOCAL — the developer's file is the
 *      only authority on what is inside a region.
 *   2. Replace each of those bodies with the same placeholder in base, local and
 *      remote. The engine now sees three identical lines where the region was.
 *   3. Merge.
 *   4. Swap the placeholders for local's bodies, and move the reported conflict
 *      line numbers to where the markers now sit.
 *
 * A region body therefore cannot conflict: neither side differs there. Edits on
 * the lines touching a region can still conflict, which is why stubs put a blank
 * line either side of every marker.
 *
 * INPUTS MUST BE HEADER-FREE BODIES. The provenance header carries a date and a
 * hash, and polish rewrites the hash, so a header that reaches the engine turns
 * into a conflict on every file. Strip it with PreserveRegions::withoutHeader()
 * and stamp the result afterwards.
 *
 * ORPHANS. If the generator has dropped a region the developer filled in, the
 * engine deletes the (masked) region and the work would vanish. The body comes
 * back in MergeResult::$orphaned and isClean() turns false; the caller must not
 * write the file, even under --accept-conflicts, because there is nowhere to put
 * the code that would not be a guess.
 */
final readonly class RegionAwareMerge
{
    public function __construct(
        private ThreeWayMerge $engine = new ThreeWayMerge,
    ) {}

    public function merge(string $base, string $local, string $remote): MergeResult
    {
        $regions = PreserveRegions::extract($local);

        if ($regions === []) {
            return $this->engine->merge($base, $local, $remote);
        }

        $names = array_keys($regions);

        $result = $this->engine->merge(
            PreserveRegions::mask($base, $names),
            PreserveRegions::mask($local, $names),
            PreserveRegions::mask($remote, $names),
        );

        $restored = PreserveRegions::unmask($result->contents, $regions);

        return new MergeResult(
            contents: $restored['content'],
            conflictLines: $this->remapConflictLines($result, $regions),
            degraded: $result->degraded,
            orphaned: $restored['orphaned'],
        );
    }

    /**
     * The engine reports conflict positions in the masked text, where a region
     * body is one placeholder line. Restoring bodies of N lines moves everything
     * after them, so a reported line is shifted by the sum over the placeholders
     * above it of (lines restored - 1).
     *
     * @param  array<string, string>  $regions
     * @return (float|int)[]
     *
     * @psalm-return list<float|int>
     */
    private function remapConflictLines(MergeResult $result, array $regions): array
    {
        if ($result->conflictLines === []) {
            return [];
        }

        $restoredLines = [];

        foreach ($regions as $name => $body) {
            $restoredLines[PreserveRegions::placeholder($name)] = $body === ''
                ? 0
                : substr_count($body, "\n") + 1;
        }

        $map = [];
        $shift = 0;

        foreach (preg_split('/\R/', $result->contents) ?: [] as $index => $line) {
            $map[$index + 1] = $index + 1 + $shift;

            if (isset($restoredLines[$line])) {
                $shift += $restoredLines[$line] - 1;
            }
        }

        return array_values(array_map(
            static fn (int $line): int|float => $map[$line] ?? $line,
            $result->conflictLines,
        ));
    }
}
