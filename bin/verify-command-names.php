#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| verify-command-names.php
|--------------------------------------------------------------------------
|
| Every Artisan command name written as a string literal is checked against
| the names the package actually registers.
|
| php -l cannot see this class of defect, for the same reason it cannot see
| a method-name typo: 'anvil:forge-api' is a perfectly valid string. It only
| stops being valid at the moment Symfony looks it up, which is after the
| caller has usually already written files to disk.
|
| Three renames have now broken delegation between commands in this package
| (anvil:api -> anvil:forge-api -> anvil:forge:api). This is the guard.
|
| Usage:
|   php bin/verify-command-names.php [src-dir] [--comments] [--ignore=REGEX]
|
|   --comments   also fail on stale names in docblocks and comments
|                (default: report them as warnings only)
|   --ignore     PCRE matched against the literal; matches are skipped.
|                For cache keys or view namespaces that share the prefix.
|
| Exit codes: 0 clean, 1 findings, 2 bad invocation.
|
*/

const NAME_SHAPE = '/^anvil:[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)*$/';

// 'anvil::docs.show' is a Blade view namespace, not a command. The double
// colon is the only thing that distinguishes it from a command name, so it
// is excluded by shape above rather than by a special case here.

$argvRest = array_slice($argv, 1);
$src = 'src';
$failOnComments = false;
$ignore = null;

foreach ($argvRest as $arg) {
    if ($arg === '--comments') {
        $failOnComments = true;
    } elseif (str_starts_with($arg, '--ignore=')) {
        $ignore = substr($arg, 9);
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Unknown option {$arg}\n");
        exit(2);
    } else {
        $src = $arg;
    }
}

if (! is_dir($src)) {
    fwrite(STDERR, "Not a directory: {$src}\n");
    exit(2);
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->isFile() && $f->getExtension() === 'php') {
        $files[] = $f->getPathname();
    }
}
sort($files);

/* ---------------------------------------------------------------------
 | Pass 1 — what the package actually registers.
 |
 | The signature property is the authority. It is read as a literal, or
 | resolved through a class constant when the signature is composed from
 | one (the shape this script exists to encourage).
 --------------------------------------------------------------------- */

/** @var array<string, string> $registered  name => file that declares it */
$registered = [];

foreach ($files as $file) {
    $tokens = token_get_all(file_get_contents($file));
    $consts = constantsIn($tokens);

    foreach (['signature', 'aliases'] as $property) {
        foreach (propertyValues($tokens, $property, $consts) as $value) {
            $name = strtok(trim($value), " \t\n\r");

            if ($name !== false && preg_match(NAME_SHAPE, $name) === 1) {
                $registered[$name] = $file;
            }
        }
    }
}

if ($registered === []) {
    fwrite(STDERR, "No command signatures found under {$src}. Wrong directory?\n");
    exit(2);
}

/* ---------------------------------------------------------------------
 | Pass 2 — every command-shaped literal, in code and in prose.
 --------------------------------------------------------------------- */

$errors = [];
$shipped = [];
$warnings = [];

foreach ($files as $file) {
    foreach (token_get_all(file_get_contents($file)) as $token) {
        if (! is_array($token)) {
            continue;
        }

        [$id, $text, $line] = $token;

        if ($id === T_CONSTANT_ENCAPSED_STRING) {
            $literal = stripcslashes(substr($text, 1, -1));

            // A literal that IS a command name is a lookup that will fail.
            if (preg_match(NAME_SHAPE, $literal) === 1) {
                if ($ignore !== null && preg_match($ignore, $literal) === 1) {
                    continue;
                }

                if (! isset($registered[$literal])) {
                    $errors[] = [$file, $line, $literal, suggest($literal, array_keys($registered))];
                }

                continue;
            }

            // A command name INSIDE a longer literal is text somebody reads:
            // an option description in $signature, a console line telling
            // them what to run next, an error message, a docblock written
            // into generated code.
            //
            // It never fails at runtime, so it survives every rename — and
            // it is the copy a user actually acts on, which makes it worse
            // than a stale comment rather than better.
            foreach (namesIn($text, $ignore) as [$name, $at]) {
                if (! isset($registered[$name])) {
                    $shipped[] = [$file, $line + $at, $name, suggest($name, array_keys($registered))];
                }
            }

            continue;
        }

        if ($id === T_COMMENT || $id === T_DOC_COMMENT) {
            foreach (namesIn($text, $ignore) as [$name, $at]) {
                if (! isset($registered[$name])) {
                    $warnings[] = [$file, $line + $at, $name, suggest($name, array_keys($registered))];
                }
            }
        }
    }
}

/* ---------------------------------------------------------------------
 | Report
 --------------------------------------------------------------------- */

echo 'Registered commands ('.count($registered)."):\n";
foreach (array_keys($registered) as $name) {
    echo "  {$name}\n";
}
echo "\n";

if ($errors !== []) {
    echo 'UNREGISTERED NAME IN CODE — these fail at runtime ('.count($errors)."):\n";
    render($errors);
}

if ($shipped !== []) {
    echo 'STALE NAME IN SHIPPED TEXT — users are told to run these ('.count($shipped)."):\n";
    render($shipped);
}

if ($warnings !== []) {
    echo ($failOnComments ? 'STALE NAME IN PROSE' : 'stale name in prose (warning)')
        .' — these mislead whoever follows them ('.count($warnings)."):\n";
    render($warnings);
}

if ($errors === [] && $shipped === [] && $warnings === []) {
    echo "No stale command names.\n";

    exit(0);
}

echo sprintf(
    "%d error(s), %d in shipped text, %d warning(s)\n",
    count($errors),
    count($shipped),
    count($warnings),
);

exit($errors !== [] || $shipped !== [] || ($failOnComments && $warnings !== []) ? 1 : 0);

/* ---------------------------------------------------------------------
 | Helpers
 --------------------------------------------------------------------- */

/**
 * Command-shaped names inside a blob of text, each with the line offset of
 * the line it sits on relative to the start of that text.
 *
 * 'anvil::docs.show' is a Blade view namespace, excluded by the (?!:).
 *
 * @return list<array{0:string,1:int}>
 */
function namesIn(string $text, ?string $ignore): array
{
    if (preg_match_all('/\\banvil:(?!:)[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)*/', $text, $m, PREG_OFFSET_CAPTURE) === 0) {
        return [];
    }

    $out = [];

    foreach ($m[0] as [$name, $offset]) {
        if ($ignore !== null && preg_match($ignore, $name) === 1) {
            continue;
        }

        $out[] = [$name, substr_count(substr($text, 0, $offset), "\n")];
    }

    return $out;
}

/**
 * @param  list<array{0:string,1:int,2:string,3:?string}>  $rows
 */
function render(array $rows): void
{
    foreach ($rows as [$file, $line, $literal, $did]) {
        printf(
            "  %s:%d  %s%s\n",
            $file,
            $line,
            $literal,
            $did !== null ? "   -> did you mean {$did}?" : '',
        );
    }
    echo "\n";
}

/**
 * Nearest registered name, when one is close enough to be the intended
 * target. Edit distance 4 covers a separator change (forge-api ->
 * forge:api) and a dropped or added segment, which is what renames in this
 * package have actually looked like.
 *
 * @param  list<string>  $candidates
 */
function suggest(string $literal, array $candidates): ?string
{
    // Final-segment match FIRST, before edit distance.
    //
    // Every rename in this package has added or changed a separator while
    // keeping the last segment: anvil:api -> anvil:forge:api,
    // anvil:docs-sync -> anvil:forge:docs-sync. Edit distance ranks those
    // badly — 'anvil:api' is 4 edits from 'anvil:diff' and 6 from
    // 'anvil:forge:api', so distance alone confidently suggests an
    // unrelated command. The shared tail is the stronger signal.
    $tail = substr($literal, (int) strrpos($literal, ':') + 1);

    $tailMatches = array_values(array_filter(
        $candidates,
        static fn (string $candidate): bool => str_ends_with($candidate, ':'.$tail),
    ));

    if (count($tailMatches) === 1) {
        return $tailMatches[0];
    }

    // Several commands share the tail (api, openapi). Pick the nearest of
    // those rather than falling through to the whole set.
    $pool = $tailMatches !== [] ? $tailMatches : $candidates;

    $best = null;
    $bestDistance = $tailMatches !== [] ? PHP_INT_MAX : 5;

    foreach ($pool as $candidate) {
        $distance = levenshtein($literal, $candidate);

        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $candidate;
        }
    }

    return $best;
}

/**
 * Class constants declared in a file, so a signature composed from one can
 * be resolved. Only literal string constants matter here.
 *
 * @param  list<array{0:int,1:string,2:int}|string>  $tokens
 * @return array<string, string>
 */
function constantsIn(array $tokens): array
{
    $out = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        if (! is_array($tokens[$i]) || $tokens[$i][0] !== T_CONST) {
            continue;
        }

        // const NAME = '...';  and  const string NAME = '...';
        $name = null;

        for ($j = $i + 1; $j < $count && $j < $i + 8; $j++) {
            $t = $tokens[$j];

            if (is_string($t) && $t === '=') {
                break;
            }

            if (is_array($t) && $t[0] === T_STRING) {
                $name = $t[1];
            }
        }

        if ($name === null) {
            continue;
        }

        for ($j = $i + 1; $j < $count && $j < $i + 12; $j++) {
            $t = $tokens[$j];

            if (is_string($t) && $t === ';') {
                break;
            }

            if (is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out[$name] = stripcslashes(substr($t[1], 1, -1));
                break;
            }
        }
    }

    return $out;
}

/**
 * String values assigned to a named property, including values built by
 * concatenating a class constant with a literal.
 *
 * @param  list<array{0:int,1:string,2:int}|string>  $tokens
 * @param  array<string, string>  $consts
 * @return list<string>
 */
function propertyValues(array $tokens, string $property, array $consts): array
{
    $out = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];

        if (! is_array($t) || $t[0] !== T_VARIABLE || $t[1] !== '$'.$property) {
            continue;
        }

        $pieces = [];

        for ($j = $i + 1; $j < $count; $j++) {
            $u = $tokens[$j];

            if (is_string($u) && $u === ';') {
                break;
            }

            if (! is_array($u)) {
                continue;
            }

            if ($u[0] === T_CONSTANT_ENCAPSED_STRING) {
                $pieces[] = stripcslashes(substr($u[1], 1, -1));
            } elseif ($u[0] === T_STRING && isset($consts[$u[1]])) {
                // self::NAME.' {--flag}'
                $pieces[] = $consts[$u[1]];
            }
        }

        // Each piece is kept on its own and never joined: an aliases array
        // holds several independent names, and a signature's name is always
        // its first piece, whether written whole or composed from a
        // constant. Joining them would invent a name like
        // 'anvil:forge:thing-altanvil:legacy:thing'.
        $out = [...$out, ...$pieces];
    }

    return $out;
}
