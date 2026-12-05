<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

/**
 * Line-oriented three-way merge (diff3).
 *
 * Given the output Anvil produced last time (`$base`), the file as it stands on
 * disk now (`$local`, possibly hand-edited), and the output Anvil would produce
 * today (`$remote`), produce a single file that keeps both sets of changes.
 *
 * Conflict semantics follow `git merge-file`: two edits with no unchanged line
 * between them conflict even when they are logically independent, which is why
 * stubs separate class members with a blank line. Clean results are
 * byte-identical to git's. The two can disagree about WHETHER something
 * conflicts when a file repeats the same line many times (`}`, blank lines),
 * because the line alignment is then ambiguous and the two diff algorithms break
 * the tie differently. Neither drops an edit; they disagree on adjacency.
 *
 * Alignment is patience-style: lines that occur exactly once on both sides are
 * anchors, and the quadratic LCS runs only on the gaps between them. That keeps
 * a 5,000-line class with a handful of edits cheap. Only a gap with no unique
 * lines at all and more than MAX_CELLS cells degrades to a whole-file conflict.
 *
 * This class has no dependencies and no I/O. It is pure string in, string out.
 */
final readonly class ThreeWayMerge
{
    /**
     * Cap on one LCS table. Applies per gap between anchors, not per file.
     * Beyond it the merge degrades to a whole-file conflict rather than
     * allocating an unbounded table.
     */
    private const int MAX_CELLS = 4_000_000;

    public function __construct(
        private string $localLabel = 'your changes',
        private string $remoteLabel = 'anvil',
    ) {}

    public function merge(string $base, string $local, string $remote): MergeResult
    {
        if ($local === $remote) {
            return MergeResult::clean($local);
        }

        if ($base === $local) {
            return MergeResult::clean($remote);
        }

        if ($base === $remote) {
            return MergeResult::clean($local);
        }

        $eol = $this->detectEol($local);

        $b = $this->split($base);
        $l = $this->split($local);
        $r = $this->split($remote);

        try {
            $chunks = $this->chunk($b, $l, $r);
        } catch (\LengthException) {
            return $this->degraded($l, $r, $eol);
        }

        $out = [];
        $conflicts = [];

        foreach ($chunks as $chunk) {
            if ($chunk->stable) {
                array_push($out, ...$chunk->base);

                continue;
            }

            $resolved = $this->resolve($chunk);

            if ($resolved !== null) {
                array_push($out, ...$resolved);

                continue;
            }

            $conflicts[] = count($out) + 1;
            $out[] = '<<<<<<< ' . $this->localLabel;
            array_push($out, ...$chunk->local);
            $out[] = '=======';
            array_push($out, ...$chunk->remote);
            $out[] = '>>>>>>> ' . $this->remoteLabel;
        }

        return new MergeResult(implode($eol, $out), $conflicts);
    }

    private function resolve(MergeChunk $chunk): ?array
    {
        if ($chunk->local === $chunk->remote) {
            return $chunk->local;
        }

        if ($chunk->base === $chunk->local) {
            return $chunk->remote;
        }

        if ($chunk->base === $chunk->remote) {
            return $chunk->local;
        }

        return null;
    }

    private function chunk(array $base, array $local, array $remote): array
    {
        $lm = $this->matches($base, $local);
        $rm = $this->matches($base, $remote);

        $nb = count($base);
        $nl = count($local);
        $nr = count($remote);

        $bi = $li = $ri = 0;
        $chunks = [];

        while (true) {
            $stable = null;

            for ($b = $bi; $b < $nb; $b++) {
                if (isset($lm[$b], $rm[$b]) && $lm[$b] >= $li && $rm[$b] >= $ri) {
                    $stable = $b;
                    break;
                }
            }

            if ($stable === null) {
                if ($bi < $nb || $li < $nl || $ri < $nr) {
                    $chunks[] = MergeChunk::unstable(
                        array_slice($base, $bi),
                        array_slice($local, $li),
                        array_slice($remote, $ri),
                    );
                }

                break;
            }

            $sl = $lm[$stable];
            $sr = $rm[$stable];

            if ($stable > $bi || $sl > $li || $sr > $ri) {
                $chunks[] = MergeChunk::unstable(
                    array_slice($base, $bi, $stable - $bi),
                    array_slice($local, $li, $sl - $li),
                    array_slice($remote, $ri, $sr - $ri),
                );
            }

            $run = 0;

            while (
                $stable + $run < $nb
                && isset($lm[$stable + $run], $rm[$stable + $run])
                && $lm[$stable + $run] === $sl + $run
                && $rm[$stable + $run] === $sr + $run
            ) {
                $run++;
            }

            $chunks[] = MergeChunk::stable(array_slice($base, $stable, $run));

            $bi = $stable + $run;
            $li = $sl + $run;
            $ri = $sr + $run;

            if ($bi >= $nb && $li >= $nl && $ri >= $nr) {
                break;
            }
        }

        return $chunks;
    }

    /**
     * Alignment of $a onto $b: index in $a => index in $b.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return array<int,int>
     */
    private function matches(array $a, array $b): array
    {
        $out = [];

        $this->align($a, 0, count($a), $b, 0, count($b), $out);

        ksort($out);

        return $out;
    }

    /**
     * Align $a[aLo, aHi) with $b[bLo, bHi), writing matches into $out.
     *
     * Common prefix and suffix first (most of any two generations of one file),
     * then unique-line anchors, then LCS on whatever gaps remain.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @param  array<int,int>  $out
     *
     * @throws \LengthException when a gap with no anchors is too large to diff
     */
    private function align(array $a, int $aLo, int $aHi, array $b, int $bLo, int $bHi, array &$out): void
    {
        while ($aLo < $aHi && $bLo < $bHi && $a[$aLo] === $b[$bLo]) {
            $out[$aLo++] = $bLo++;
        }

        while ($aLo < $aHi && $bLo < $bHi && $a[$aHi - 1] === $b[$bHi - 1]) {
            $out[--$aHi] = --$bHi;
        }

        if ($aLo >= $aHi || $bLo >= $bHi) {
            return;
        }

        $anchors = $this->anchors($a, $aLo, $aHi, $b, $bLo, $bHi);

        if ($anchors !== []) {
            $pa = $aLo;
            $pb = $bLo;

            foreach ($anchors as [$i, $j]) {
                $this->align($a, $pa, $i, $b, $pb, $j, $out);
                $out[$i] = $j;
                $pa = $i + 1;
                $pb = $j + 1;
            }

            $this->align($a, $pa, $aHi, $b, $pb, $bHi, $out);

            return;
        }

        throw_if(($aHi - $aLo) * ($bHi - $bLo) > self::MAX_CELLS, \LengthException::class, 'Diff gap too large.');

        $pairs = $this->lcs(
            array_slice($a, $aLo, $aHi - $aLo),
            array_slice($b, $bLo, $bHi - $bLo),
        );

        foreach ($pairs as $i => $j) {
            $out[$i + $aLo] = $j + $bLo;
        }
    }

    /**
     * Lines that occur exactly once in each range, reduced to the longest
     * increasing subsequence so the anchors never cross.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     * @return list<array{int, int}> [index in $a, index in $b], ascending in both
     */
    private function anchors(array $a, int $aLo, int $aHi, array $b, int $bLo, int $bHi): array
    {
        $countA = [];
        $countB = [];

        for ($i = $aLo; $i < $aHi; $i++) {
            $countA[$a[$i]] = ($countA[$a[$i]] ?? 0) + 1;
        }

        for ($j = $bLo; $j < $bHi; $j++) {
            $countB[$b[$j]] = ($countB[$b[$j]] ?? 0) + 1;
        }

        $posB = [];

        for ($j = $bLo; $j < $bHi; $j++) {
            if ($countB[$b[$j]] === 1 && ($countA[$b[$j]] ?? 0) === 1) {
                $posB[$b[$j]] = $j;
            }
        }

        $pairs = [];

        for ($i = $aLo; $i < $aHi; $i++) {
            if (isset($posB[$a[$i]])) {
                $pairs[] = [$i, $posB[$a[$i]]];
            }
        }

        if ($pairs === []) {
            return [];
        }

        // Longest increasing subsequence on the $b index (patience sorting).
        $tails = [];
        $tailIdx = [];
        $prev = [];

        foreach ($pairs as $k => [, $j]) {
            $lo = 0;
            $hi = count($tails);

            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);

                if ($tails[$mid] < $j) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }

            $tails[$lo] = $j;
            $tailIdx[$lo] = $k;
            $prev[$k] = $lo > 0 ? $tailIdx[$lo - 1] : null;
        }

        $result = [];
        $k = $tailIdx[count($tails) - 1];

        while ($k !== null) {
            $result[] = $pairs[$k];
            $k = $prev[$k];
        }

        return array_reverse($result);
    }

    private function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);

        if ($n === 0 || $m === 0) {
            return [];
        }

        $dp = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $dp[$i][$j] = $a[$i] === $b[$j]
                    ? $dp[$i + 1][$j + 1] + 1
                    : max($dp[$i + 1][$j], $dp[$i][$j + 1]);
            }
        }

        $out = [];
        $i = $j = 0;

        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $out[$i] = $j;
                $i++;
                $j++;
            } elseif ($dp[$i + 1][$j] >= $dp[$i][$j + 1]) {
                $i++;
            } else {
                $j++;
            }
        }

        return $out;
    }

    private function degraded(array $local, array $remote, string $eol): MergeResult
    {
        $out = ['<<<<<<< ' . $this->localLabel];
        array_push($out, ...$local);
        $out[] = '=======';
        array_push($out, ...$remote);
        $out[] = '>>>>>>> ' . $this->remoteLabel;

        return new MergeResult(implode($eol, $out), [1], degraded: true);
    }

    private function split(string $text): array
    {
        if ($text === '') {
            return [];
        }

        return explode("\n", str_replace("\r\n", "\n", $text));
    }

    private function detectEol(string $text): string
    {
        return str_contains($text, "\r\n") ? "\r\n" : "\n";
    }
}
