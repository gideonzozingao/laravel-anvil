<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

/**
 * Lets hand-written code survive regeneration.
 *
 * A generator normally has two options for an existing file: skip it (and stay
 * stale forever) or overwrite it (and destroy whatever someone added). Neither is
 * acceptable for a tool you are meant to run repeatedly, which is why most people
 * run a generator exactly once and then maintain the output by hand.
 *
 * Two mechanisms, usable independently:
 *
 * 1. KEEP REGIONS. Anything between markers is lifted out of the existing file and
 *    spliced into the newly generated one:
 *
 *        // anvil:keep:start relations
 *        public function activeSubscription(): HasOne { … }
 *        // anvil:keep:end
 *
 *    Markers are matched by name, so reordering the template does not lose them.
 *
 * 2. CONTENT HASH. A header records the hash of the body Anvil produced. On the
 *    next run the file's actual hash is compared: unchanged means safe to
 *    overwrite, changed means a human edited it and --force alone should not
 *    silently discard the work.
 *
 * Marker syntax is comment-style agnostic, so the same mechanism works in PHP,
 * Blade, YAML, JS and CSS output.
 *
 * THREE-WAY MERGE. Keep regions take precedence over merge: mask() swaps every
 * region body for an identical placeholder in base, local and remote, so the
 * merge engine cannot see — and so cannot conflict on — a region. unmask() puts
 * local's bodies back afterwards. See RegionAwareMerge.
 */
final class PreserveRegions
{
    /**
     * Matches `anvil:keep:start <name>` in //, #, /* … *\/, {{-- --}} or <!-- --> form.
     *
     * Only horizontal whitespace may follow the name. `\s*` here would swallow the
     * newline AND the next line's indentation, which then goes missing from the
     * region body on every round trip.
     */
    private const string START = '/(?:\/\/|#|\/\*|\{\{--|<!--)\s*anvil:keep:start\s+([\w.-]+)[ \t]*(?:\*\/|--\}\}|-->)?[ \t]*\R?/i';

    private const string END = '/(?:\/\/|#|\/\*|\{\{--|<!--)\s*anvil:keep:end[ \t]*(?:\*\/|--\}\}|-->)?[ \t]*\R?/i';

    private const string HASH_PATTERN = '/@anvil-hash\s+([a-f0-9]{64})/i';

    /**
     * Pull every keep region out of a file.
     *
     * @return array<string, string> name => body (without the marker lines)
     */
    public static function extract(string $contents): array
    {
        if (! preg_match_all(self::START, $contents, $starts, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $regions = [];

        foreach ($starts[0] as $index => [$startMatch, $startOffset]) {
            $name = trim($starts[1][$index][0]);
            $bodyStart = $startOffset + strlen($startMatch);

            if (! preg_match(self::END, $contents, $endMatch, PREG_OFFSET_CAPTURE, $bodyStart)) {
                // An unterminated region is a syntax error waiting to happen;
                // dropping it is safer than guessing where it ends.
                continue;
            }

            // The raw body runs up to the end marker, so it carries the end
            // marker's own indentation as trailing whitespace. Strip that along
            // with the final newline; the marker keeps its indent separately.
            $raw = substr($contents, $bodyStart, $endMatch[0][1] - $bodyStart);

            $regions[$name] = rtrim($raw, "\r\n\t ");
        }

        return $regions;
    }

    /**
     * Splice the existing file's keep regions into freshly generated content.
     *
     * @return array{content: string, restored: list<string>, orphaned: array<string, string>}
     *                                                                                         orphaned = regions with no matching marker in the new template; the
     *                                                                                         caller decides whether to warn, refuse, or append them.
     */
    public static function merge(string $generated, string $existing): array
    {
        $regions = self::extract($existing);

        if ($regions === []) {
            return ['content' => $generated, 'restored' => [], 'orphaned' => []];
        }

        $restored = [];
        $slots = self::extract($generated);

        foreach ($regions as $name => $body) {
            if (! array_key_exists($name, $slots)) {
                continue;
            }

            $generated = self::replaceRegion($generated, $name, $body);
            $restored[] = $name;
        }

        $orphaned = array_diff_key($regions, $slots);

        // A region whose body is only whitespace was never used; do not report it.
        $orphaned = array_filter($orphaned, static fn(string $body): bool => trim($body) !== '');

        return ['content' => $generated, 'restored' => $restored, 'orphaned' => $orphaned];
    }

    /**
     * Replace the body of one named region, keeping the caller's marker lines
     * and the end marker's indentation.
     */
    private static function replaceRegion(string $contents, string $name, string $body): string
    {
        $quoted = preg_quote($name, '/');

        $pattern = '/((?:\/\/|#|\/\*|\{\{--|<!--)\s*anvil:keep:start\s+' . $quoted . '[ \t]*(?:\*\/|--\}\}|-->)?[ \t]*\R)'
            . '(.*?)'
            . '([ \t]*)'
            . '((?:\/\/|#|\/\*|\{\{--|<!--)\s*anvil:keep:end)/is';

        return (string) preg_replace_callback(
            $pattern,
            static fn(array $m): string => $m[1] . ($body === '' ? '' : $body . "\n") . $m[3] . $m[4],
            $contents,
            1,
        );
    }

    // -----------------------------------------------------------------------
    // Masking, for three-way merge
    // -----------------------------------------------------------------------

    /**
     * The stand-in for a region body while a merge is running. It must be
     * byte-identical in base, local and remote, and unambiguous: the closing
     * `@@` stops `relations` matching inside `relations.extra`.
     */
    public static function placeholder(string $name): string
    {
        return "@@anvil-keep:{$name}@@";
    }

    /**
     * Replace the body of each named region with its placeholder. Regions that
     * do not exist in this text are left alone.
     *
     * @param  list<string>  $names
     */
    public static function mask(string $contents, array $names): string
    {
        foreach ($names as $name) {
            $contents = self::replaceRegion($contents, $name, self::placeholder($name));
        }

        return $contents;
    }

    /**
     * Put the given bodies back in place of their placeholders.
     *
     * Works on placeholders rather than on region structure, so it still
     * restores correctly when a conflicted merge has duplicated the markers.
     *
     * @param  array<string, string>  $regions  name => body, from extract() on the local file
     * @return array{content: string, orphaned: array<string, string>}
     *                                                                orphaned = non-blank bodies whose placeholder did not survive the merge,
     *                                                                i.e. the generator dropped the region. They are returned, never
     *                                                                discarded: the caller must not write a file that silently loses them.
     */
    public static function unmask(string $merged, array $regions): array
    {
        $orphaned = [];

        foreach ($regions as $name => $body) {
            $token = self::placeholder($name);

            if (! str_contains($merged, $token)) {
                if (trim($body) !== '') {
                    $orphaned[$name] = $body;
                }

                continue;
            }

            // The placeholder sits on its own line. An empty body must take that
            // whole line with it, whatever line ending follows (the engine joins
            // with the file's own, which may be CRLF), or every round trip adds
            // a blank line.
            if ($body === '') {
                $merged = (string) preg_replace('/' . preg_quote($token, '/') . '\R/', '', $merged);
            }

            $merged = str_replace($token, $body, $merged);
        }

        return ['content' => $merged, 'orphaned' => $orphaned];
    }

    // -----------------------------------------------------------------------
    // Modification detection
    // -----------------------------------------------------------------------

    /**
     * Prepend the provenance header carrying the body hash.
     *
     * The comment style follows the file extension so the header is valid in the
     * language it lands in.
     *
     * @param  string|null  $hashOf  hash this text instead of $contents. After a
     *                               merge, pass the generator's output here: the
     *                               file then still reads as modified, because it
     *                               contains hand edits. Hashing the merged body
     *                               would make it read as untouched, and a later
     *                               plain --force would overwrite those edits.
     */
    public static function stamp(string $contents, string $path, string $version = 'dev', ?string $hashOf = null): string
    {
        $hash = self::hash($hashOf ?? $contents);
        $date = date('Y-m-d');

        $lines = [
            "@generated by zuqongtech/laravel-anvil {$version} on {$date}",
            "@anvil-hash {$hash}",
            'Regenerate with --force. Anvil refuses to overwrite this file once the',
            'hash stops matching, so hand edits are safe; wrap them in',
            'anvil:keep:start / anvil:keep:end to carry them across regenerations.',
        ];

        return match (self::commentStyle($path)) {
            'blade' => '{{--' . "\n    " . implode("\n    ", $lines) . "\n--}}\n" . $contents,
            'hash' => '# ' . implode("\n# ", $lines) . "\n" . $contents,
            'html' => '<!--' . "\n    " . implode("\n    ", $lines) . "\n-->\n" . $contents,
            // PHP: the header goes after the opening tag, not before it.
            default => self::stampPhp($contents, $lines),
        };
    }

    /**
     * @param  list<string>  $lines
     */
    private static function stampPhp(string $contents, array $lines): string
    {
        $block = "/**\n * " . implode("\n * ", $lines) . "\n */\n";

        // After `<?php` and any `declare(strict_types=1);`, before `namespace`.
        if (preg_match('/^(<\?php\s*\R+(?:declare\s*\([^)]*\)\s*;\s*\R+)?)/', $contents, $match) === 1) {
            return $match[1] . $block . substr($contents, strlen($match[1]));
        }

        return $block . $contents;
    }

    /**
     * Has this file been edited since Anvil wrote it?
     *
     * Unstamped files return true: without a recorded hash there is no way to know
     * the content is Anvil's, and assuming it is risks eating hand-written code.
     */
    public static function isModified(string $contents): bool
    {
        if (preg_match(self::HASH_PATTERN, $contents, $match) !== 1) {
            return true;
        }

        return ! hash_equals($match[1], self::hash(self::withoutHeader($contents)));
    }

    public static function isStamped(string $contents): bool
    {
        return preg_match(self::HASH_PATTERN, $contents) === 1;
    }

    /**
     * The hash covers the body only, and ignores line-ending and trailing-newline
     * differences — a checkout on Windows should not read as "edited".
     */
    public static function hash(string $contents): string
    {
        return hash('sha256', rtrim(str_replace("\r\n", "\n", $contents)) . "\n");
    }

    /**
     * Strip the provenance header so the remaining body can be hashed.
     *
     * `[^\r\n]` is deliberate. `[^\R]` is not "anything but a newline": PCRE2
     * rejects `\R` inside a character class, so the pattern fails to compile,
     * preg_replace returns null, and the header is never stripped — which makes
     * isModified() true for every file Anvil has ever written.
     */
    public static function withoutHeader(string $contents): string
    {
        $patterns = [
            '/\/\*\*\s*\R(?:\s*\*.*\R)*?\s*\*\s*@anvil-hash[^\r\n]*\R(?:\s*\*.*\R)*?\s*\*\/\s*\R/',
            '/\{\{--(?:(?!--\}\}).)*?@anvil-hash(?:(?!--\}\}).)*?--\}\}\s*\R/s',
            '/<!--(?:(?!-->).)*?@anvil-hash(?:(?!-->).)*?-->\s*\R/s',
            // Starts at the first line of the comment block, not at the hash line:
            // the @generated line sits above it and would otherwise be left behind.
            '/^(?:#[^\r\n]*\R)*?#[^\r\n]*@anvil-hash[^\r\n]*\R(?:#[^\r\n]*\R)*/m',
        ];

        foreach ($patterns as $pattern) {
            $stripped = preg_replace($pattern, '', $contents, 1);

            if ($stripped !== null && $stripped !== $contents) {
                return $stripped;
            }
        }

        return $contents;
    }

    private static function commentStyle(string $path): string
    {
        $name = strtolower(basename($path));

        return match (true) {
            str_ends_with($name, '.blade.php') => 'blade',
            str_ends_with($name, '.yaml'), str_ends_with($name, '.yml') => 'hash',
            str_ends_with($name, '.html'), str_ends_with($name, '.htm') => 'html',
            default => 'php',
        };
    }

    /**
     * Everything a generator needs to decide what to do with one file.
     *
     * @return array{
     *     exists: bool, modified: bool, stamped: bool,
     *     content: string, restored: list<string>, orphaned: array<string, string>
     * }
     */
    public static function reconcile(string $path, string $generated, string $version = 'dev'): array
    {
        if (! is_file($path)) {
            return [
                'exists' => false,
                'modified' => false,
                'stamped' => false,
                'content' => self::stamp($generated, $path, $version),
                'restored' => [],
                'orphaned' => [],
            ];
        }

        $existing = (string) file_get_contents($path);
        $merged = self::merge($generated, $existing);

        return [
            'exists' => true,
            'modified' => self::isModified($existing),
            'stamped' => self::isStamped($existing),
            'content' => self::stamp($merged['content'], $path, $version),
            'restored' => $merged['restored'],
            'orphaned' => $merged['orphaned'],
        ];
    }
}
