#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| fix-command-names.php
|--------------------------------------------------------------------------
|
| Rewrites stale Artisan command names left behind by a rename.
|
| Companion to verify-command-names.php: that one finds them, this one
| closes them. Hand-editing a hundred docblock mentions is how the next
| generation of stale names gets created, because the pass is never quite
| complete and the misses are invisible.
|
| By default it touches COMMENTS ONLY. Code literals are left alone on
| purpose: the right fix for those is a class constant the callers can
| reference, not another string with today's spelling in it. --code is
| available for when you want the stopgap anyway.
|
| Dry run unless --write is passed.
|
| Usage:
|   php bin/fix-command-names.php src                 # show what would change
|   php bin/fix-command-names.php src --write         # apply, comments only
|   php bin/fix-command-names.php src --text --write  # also shipped text
|   php bin/fix-command-names.php src --code --write  # also command literals
|
*/

/*
| Old name => current registered name.
|
| Four generations of names are live in this tree at once, so the map has
| to cover all of them. Edit it when you rename again — and if you find
| yourself editing it, that is the argument for the constants.
|
| Keys are matched longest-first, and a match must not be followed by
| another name character, so 'anvil:forge' cannot eat the prefix of
| 'anvil:forge-api' or 'anvil:forge:api'.
*/
const MAP = [
    // generation 1 — anvil:generate*
    'anvil:generate-apidocs' => 'anvil:forge:apidocs',
    'anvil:generate-openapi' => 'anvil:forge:openapi',
    'anvil:generate-graphql' => 'anvil:forge:graphql',
    'anvil:generate-client' => 'anvil:forge:client',
    'anvil:generate-api' => 'anvil:forge:api',
    'anvil:generate-web' => 'anvil:forge:webapp',
    'anvil:generate' => 'anvil:forge:app-scaffold',

    // generation 2 — anvil:forge, anvil:api, anvil:openapi
    'anvil:openapi' => 'anvil:forge:openapi',
    'anvil:api' => 'anvil:forge:api',
    'anvil:forge' => 'anvil:forge:app-scaffold',

    // generation 3 — anvil:forge-*
    'anvil:forge-apidocs' => 'anvil:forge:apidocs',
    'anvil:forge-webapp' => 'anvil:forge:webapp',
    'anvil:forge-graphql' => 'anvil:forge:graphql',
    'anvil:forge-client' => 'anvil:forge:client',
    'anvil:forge-auth' => 'anvil:forge:auth',
    'anvil:forge-api' => 'anvil:forge:api',
    'anvil:docs-sync' => 'anvil:forge:docs-sync',
];

/*
| Names that look like commands and are not. These are never rewritten,
| whatever the map says.
|
|   anvil:keep:start / anvil:keep:end   PreserveRegions markers written into
|                                       generated files; changing them
|                                       orphans every preserved block in
|                                       every consumer's codebase
|   anvil:v{n}:*                        CacheKey namespaces
|   anvil:merge                         GeneratedBlobStore key
*/
const NEVER = '/^anvil:(keep:|v\d+:|merge$)/';

$argvRest = array_slice($argv, 1);
$src = 'src';
$write = false;
$includeCode = false;
$includeText = false;

foreach ($argvRest as $arg) {
    match (true) {
        $arg === '--write' => $write = true,
        $arg === '--code' => $includeCode = true,
        $arg === '--text' => $includeText = true,
        str_starts_with($arg, '--') => exit(fwrite(STDERR, "Unknown option {$arg}\n") && false ? 2 : 2),
        default => $src = $arg,
    };
}

if (! is_dir($src)) {
    fwrite(STDERR, "Not a directory: {$src}\n");
    exit(2);
}

// Longest key first, so a shorter key can never claim a longer name's prefix.
$map = MAP;
uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $files[] = $f->getPathname();
    }
}
sort($files);

$totalChanges = 0;
$changedFiles = 0;

foreach ($files as $file) {
    $original = file_get_contents($file);
    $tokens = token_get_all($original);

    $out = '';
    $changes = [];

    foreach ($tokens as $token) {
        if (is_string($token)) {
            $out .= $token;

            continue;
        }

        [$id, $text, $line] = $token;

        $rewritable = $id === T_COMMENT || $id === T_DOC_COMMENT;

        if (! $rewritable && $id === T_CONSTANT_ENCAPSED_STRING) {
            // A literal that IS a command name is a lookup, and the right
            // fix for it is a class constant the callers can reference —
            // not another string carrying today's spelling. --text leaves
            // those alone and rewrites only names embedded in longer
            // strings: option descriptions, console lines, error messages,
            // docblocks written into generated code. --code rewrites both.
            $isWholeName = preg_match(
                '/^anvil:[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)*$/',
                stripcslashes(substr($text, 1, -1)),
            ) === 1;

            $rewritable = $isWholeName ? $includeCode : ($includeText || $includeCode);
        }

        if (! $rewritable) {
            $out .= $text;

            continue;
        }

        $out .= rewrite($text, $map, $line, $changes);
    }

    if ($changes === []) {
        continue;
    }

    $changedFiles++;
    $totalChanges += count($changes);

    echo $file."\n";

    foreach ($changes as [$at, $from, $to]) {
        printf("  %s:%d  %s -> %s\n", $file, $at, $from, $to);
    }

    if (! $write) {
        continue;
    }

    // Reassembling from tokens is lossless for everything this script does
    // not deliberately change, so a failed write leaves the file untouched
    // rather than half-rewritten.
    if (file_put_contents($file, $out) === false) {
        fwrite(STDERR, "FAILED to write {$file}\n");
        exit(1);
    }
}

echo "\n";

if ($totalChanges === 0) {
    echo "No stale command names to rewrite.\n";
    exit(0);
}

printf(
    "%s %d name(s) across %d file(s).%s\n",
    $write ? 'Rewrote' : 'Would rewrite',
    $totalChanges,
    $changedFiles,
    $write ? '' : ' Pass --write to apply.',
);

if (! $includeCode) {
    echo $includeText
        ? "Comments and embedded text. Whole-literal command names were left alone — fix those with a class constant.\n"
        : "Comments only. String literals were left alone — --text also fixes names inside console output and option descriptions.\n";
}

exit(0);

/**
 * @param  array<string, string>  $map
 * @param  list<array{0:int,1:string,2:string}>  $changes
 */
function rewrite(string $text, array $map, int $line, array &$changes): string
{
    $count = 0;

    foreach ($map as $from => $to) {
        // The name must not run on into another name character, or
        // 'anvil:forge' would claim the head of 'anvil:forge:api'.
        $pattern = '/'.preg_quote($from, '/').'(?![:\-a-zA-Z0-9])/';

        if (preg_match(NEVER, $from) === 1) {
            continue;
        }

        $text = preg_replace_callback(
            $pattern,
            static function (array $m) use (&$text, $from, $to, $line, &$changes): string {
                // Report the line the name sits on, not the line the
                // docblock opened on — a 30-line docblock with eight stale
                // names is otherwise eight identical-looking findings.
                // Replacements never add or remove newlines, so counting
                // against the partly-rewritten text stays correct.
                $at = $line + substr_count(substr($text, 0, $m[0][1]), "\n");

                $changes[] = [$at, $from, $to];

                return $to;
            },
            $text,
            -1,
            $count,
            PREG_OFFSET_CAPTURE,
        ) ?? $text;
    }

    return $text;
}
