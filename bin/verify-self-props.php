#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| verify-self-props.php
|--------------------------------------------------------------------------
|
| Resolves every $this->property fetch against the properties the class
| actually declares — its own, its promoted constructor parameters, the
| properties of every trait it uses (transitively), its parents, and any
| @property / @mixin annotations.
|
| This is the sibling of verify-self-calls.php, one level over. That tool
| exists because php -l cannot see a method-name typo. It cannot see a
| missing property either:
|
|     $this->schemaGenerator->generate($meta, $options);
|
| parses cleanly whether or not $schemaGenerator was ever declared. Delete
| the constructor and the file still lints, still passes Pint, still
| imports — and throws "Call to a member function generate() on null" at
| runtime, once per record, with the reason swallowed by whatever catches
| it.
|
| That is not hypothetical. One commit in this repository removed a
| promoted constructor from three generator classes and the bottom half of
| a fourth; nothing in the toolchain noticed until a user ran the command.
|
| Usage:
|   php bin/verify-self-props.php [src-dir] [--strict]
|
|   --strict   also fail on fetches whose declaring ancestor could not be
|              resolved (a vendor parent, usually). Off by default, since
|              those are frequently legitimate.
|
| Exit codes: 0 clean, 1 findings, 2 bad invocation.
|
*/

$argvRest = array_slice($argv, 1);
$src = 'src';
$strict = false;

foreach ($argvRest as $arg) {
    if ($arg === '--strict') {
        $strict = true;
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

/**
 * @var array<string, array{
 *     file: string,
 *     kind: string,
 *     parent: ?string,
 *     traits: list<string>,
 *     props: array<string, true>,
 *     magic: bool,
 *     fetches: list<array{name: string, line: int}>
 * }> $types
 */
$types = [];

foreach ($files as $file) {
    foreach (parseFile($file) as $name => $type) {
        // Short names collide across namespaces only rarely in one package,
        // and resolving use-statements fully would mean a second pass for
        // little gain. A collision merges the property sets, which can hide
        // a finding but never invents one.
        if (isset($types[$name])) {
            $types[$name]['props'] += $type['props'];
            $types[$name]['fetches'] = [...$types[$name]['fetches'], ...$type['fetches']];
            $types[$name]['traits'] = array_values(array_unique([...$types[$name]['traits'], ...$type['traits']]));
            $types[$name]['magic'] = $types[$name]['magic'] || $type['magic'];

            continue;
        }

        $types[$name] = $type;
    }
}

$errors = [];
$contracts = [];
$unknownAncestor = [];

foreach ($types as $name => $type) {
    if ($type['fetches'] === []) {
        continue;
    }

    $resolved = resolveProps($name, $types, $seen);
    $ancestorMissing = $resolved === null;
    $available = $resolved ?? collectOwn($name, $types);

    if (magicAnywhere($name, $types)) {
        continue;
    }

    foreach ($type['fetches'] as $fetch) {
        if (isset($available[$fetch['name']])) {
            continue;
        }

        $row = [
            relative($type['file'], $src),
            $fetch['line'],
            $name,
            $fetch['name'],
            nearest($fetch['name'], array_keys($available)),
        ];

        if ($ancestorMissing) {
            $unknownAncestor[] = $row;
        } elseif ($type['kind'] === 'trait') {
            // A trait has no ancestry of its own: reading $this->foo is an
            // implicit contract on whatever class uses it, not a property
            // that is null. Real, but a different fix — declare it in the
            // trait, or document it with @property / @mixin.
            $contracts[] = $row;
        } else {
            $errors[] = $row;
        }
    }
}

printf("Resolved %d type(s) under %s\n\n", count($types), rtrim($src, '/'));

if ($errors !== []) {
    printf("❌ %d undeclared propert%s — these are null at runtime:\n\n", count($errors), count($errors) === 1 ? 'y' : 'ies');
    render($errors);
}

if ($contracts !== []) {
    printf(
        "⚠️  %d implicit trait contract(s) — the using class must declare these:\n\n",
        count($contracts),
    );
    render($contracts);
    echo "   Declare the property in the trait, or document it with @property\n";
    echo "   or @mixin so the contract is visible to a reader and to this tool.\n\n";
}

if ($unknownAncestor !== []) {
    printf(
        "%s %d fetch(es) whose declaring ancestor could not be resolved:\n\n",
        $strict ? '❌' : '⚠️ ',
        count($unknownAncestor),
    );
    render($unknownAncestor);
    echo "   These may be legitimate — a property on a vendor parent, or one\n";
    echo "   declared via @property on a class outside this tree.\n\n";
}

if ($errors === [] && $contracts === [] && $unknownAncestor === []) {
    echo "✅ Every \$this->property resolves to a declaration.\n";

    exit(0);
}

exit($errors !== [] || ($strict && ($contracts !== [] || $unknownAncestor !== [])) ? 1 : 0);

/* --------------------------------------------------------------------- */

/**
 * @param  list<array{0:string,1:int,2:string,3:string,4:?string}>  $rows
 */
function render(array $rows): void
{
    foreach ($rows as [$file, $line, $class, $prop, $did]) {
        printf(
            "   %s:%d  %s::\$%s%s\n",
            $file,
            $line,
            $class,
            $prop,
            $did !== null ? "   -> did you mean \${$did}?" : '',
        );
    }
    echo "\n";
}

function relative(string $path, string $src): string
{
    $prefix = rtrim($src, '/').'/';

    return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
}

/**
 * @param  list<string>  $candidates
 */
function nearest(string $prop, array $candidates): ?string
{
    $best = null;
    $bestDistance = 3;

    foreach ($candidates as $candidate) {
        $distance = levenshtein(strtolower($prop), strtolower($candidate));

        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $best = $candidate;
        }
    }

    return $best;
}

/**
 * Own properties only, ignoring the inheritance chain.
 *
 * @param  array<string, array<string, mixed>>  $types
 * @return array<string, true>
 */
function collectOwn(string $name, array $types): array
{
    /** @var array<string, true> */
    return $types[$name]['props'] ?? [];
}

/**
 * Every property reachable from a type, or null when an ancestor or trait
 * is not present in the scanned tree.
 *
 * @param  array<string, array<string, mixed>>  $types
 * @return array<string, true>|null
 */
function resolveProps(string $name, array $types, ?array &$seen = null, array $stack = []): ?array
{
    if (in_array($name, $stack, true)) {
        return [];
    }

    if (! isset($types[$name])) {
        return null;
    }

    $stack[] = $name;
    /** @var array<string, true> $props */
    $props = $types[$name]['props'];
    $complete = true;

    foreach ($types[$name]['traits'] as $trait) {
        $inherited = resolveProps($trait, $types, $seen, $stack);

        if ($inherited === null) {
            $complete = false;

            continue;
        }

        $props += $inherited;
    }

    $parent = $types[$name]['parent'];

    if ($parent !== null) {
        $inherited = resolveProps($parent, $types, $seen, $stack);

        if ($inherited === null) {
            $complete = false;
        } else {
            $props += $inherited;
        }
    }

    return $complete ? $props : null;
}

/**
 * A class with __get (its own, a trait's or a parent's) resolves anything
 * at runtime, so a missing declaration is not a defect there.
 *
 * @param  array<string, array<string, mixed>>  $types
 */
function magicAnywhere(string $name, array $types, array $stack = []): bool
{
    if (in_array($name, $stack, true) || ! isset($types[$name])) {
        return false;
    }

    if ($types[$name]['magic']) {
        return true;
    }

    $stack[] = $name;

    foreach ([...$types[$name]['traits'], $types[$name]['parent']] as $related) {
        if (is_string($related) && magicAnywhere($related, $types, $stack)) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, array{
 *     file: string, kind: string, parent: ?string, traits: list<string>,
 *     props: array<string, true>, magic: bool,
 *     fetches: list<array{name: string, line: int}>
 * }>
 */
function parseFile(string $file): array
{
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);

    $out = [];
    $current = null;
    $depth = 0;
    $classDepth = null;

    // A class-level docblock sits BEFORE the T_CLASS token, so @property and
    // @mixin on it are read while $current is still null. Hold the most
    // recent one and attribute it when the class opens.
    $pendingDoc = null;

    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[$i];

        if (is_string($t)) {
            if ($t === '{') {
                $depth++;
            } elseif ($t === '}') {
                $depth--;

                if ($current !== null && $depth === $classDepth) {
                    $current = null;
                    $classDepth = null;
                }
            }

            continue;
        }

        [$id, $text, $line] = $t;

        if ($id === T_CLASS || $id === T_TRAIT || $id === T_INTERFACE || $id === T_ENUM) {
            // `CacheInvalidationListener::class` is a T_CLASS token too. Left
            // unguarded it makes the NEXT identifier look like a class name,
            // so `$this->app->make(Foo::class)->subscribe()` invents a class
            // called "subscribe" and every $this-> fetch after it is
            // attributed to that fiction.
            if (previousIsDoubleColon($tokens, $i)) {
                continue;
            }

            // A declaration is `class` + whitespace + NAME, with nothing in
            // between. Scanning ahead for the next T_STRING is too loose: it
            // walks past `new class(...) implements`, `Foo::class` reached by
            // some other route, and anything else that puts an identifier
            // further along the line, then treats that identifier as a class
            // and misattributes every $this-> fetch after it.
            $name = declaredName($tokens, $i, $count);

            if ($name === null) {
                continue;
            }

            $current = $name;
            $classDepth = $depth;

            $props = [];
            $traits = [];

            if ($pendingDoc !== null) {
                foreach (docblockProps($pendingDoc) as $prop) {
                    $props[$prop] = true;
                }

                $traits = docblockMixins($pendingDoc);
                $pendingDoc = null;
            }

            $out[$name] = [
                'file' => $file,
                'kind' => $id === T_TRAIT ? 'trait' : 'class',
                'parent' => null,
                'traits' => $traits,
                'props' => $props,
                'magic' => false,
                'fetches' => [],
            ];

            continue;
        }

        if ($current === null) {
            if ($id === T_DOC_COMMENT) {
                $pendingDoc = $text;
            } elseif ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_ATTRIBUTE) {
                // Anything else between the docblock and the class means the
                // docblock belonged to something else (a use statement, a
                // namespace declaration, a function).
                $pendingDoc = in_array($id, [T_FINAL, T_ABSTRACT, T_READONLY], true) ? $pendingDoc : null;
            }

            continue;
        }

        if ($id === T_EXTENDS) {
            $out[$current]['parent'] = nextString($tokens, $i, $count);

            continue;
        }

        // `use Foo;` inside a class body is a trait import; at the top of the
        // file it is a namespace import, which $current === null excludes.
        if ($id === T_USE) {
            foreach (traitNames($tokens, $i, $count) as $trait) {
                $out[$current]['traits'][] = $trait;
            }

            continue;
        }

        if ($id === T_FUNCTION) {
            $fn = nextString($tokens, $i, $count);

            if ($fn === '__get') {
                $out[$current]['magic'] = true;
            }

            if ($fn === '__construct') {
                foreach (promotedParams($tokens, $i, $count) as $prop) {
                    $out[$current]['props'][$prop] = true;
                }
            }

            continue;
        }

        // A declared property: a visibility/static/readonly run ending in a
        // T_VARIABLE, outside any function body.
        if (in_array($id, [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_VAR, T_READONLY], true)) {
            $prop = propertyName($tokens, $i, $count);

            if ($prop !== null) {
                $out[$current]['props'][$prop] = true;
            }

            continue;
        }

        if ($id === T_DOC_COMMENT) {
            foreach (docblockProps($text) as $prop) {
                $out[$current]['props'][$prop] = true;
            }

            foreach (docblockMixins($text) as $mixin) {
                $out[$current]['traits'][] = $mixin;
            }

            continue;
        }

        // $this->foo — a fetch only when NOT immediately called.
        if ($id === T_VARIABLE && $text === '$this') {
            $j = skipWhitespace($tokens, $i + 1, $count);

            if (! isset($tokens[$j]) || ! is_array($tokens[$j]) || $tokens[$j][0] !== T_OBJECT_OPERATOR) {
                continue;
            }

            $k = skipWhitespace($tokens, $j + 1, $count);

            if (! isset($tokens[$k]) || ! is_array($tokens[$k]) || $tokens[$k][0] !== T_STRING) {
                continue;
            }

            $after = skipWhitespace($tokens, $k + 1, $count);

            if (isset($tokens[$after]) && is_string($tokens[$after]) && $tokens[$after] === '(') {
                continue; // method call — verify-self-calls.php owns these
            }

            $out[$current]['fetches'][] = ['name' => $tokens[$k][1], 'line' => $tokens[$k][2]];
        }
    }

    return $out;
}

/**
 * The name in a `class Foo` / `trait Foo` / `enum Foo` declaration.
 *
 * Returns null for anonymous classes and for any `class` token that is not
 * a declaration, because in those cases the very next meaningful token is
 * something other than a bare identifier.
 */
function declaredName(array $tokens, int $i, int $count): ?string
{
    $j = skipWhitespace($tokens, $i + 1, $count);

    if (! isset($tokens[$j]) || ! is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING) {
        return null;
    }

    return $tokens[$j][1];
}

function previousIsDoubleColon(array $tokens, int $i): bool
{
    for ($j = $i - 1; $j >= 0; $j--) {
        $t = $tokens[$j];

        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        return is_array($t) && $t[0] === T_DOUBLE_COLON;
    }

    return false;
}

function skipWhitespace(array $tokens, int $i, int $count): int
{
    while ($i < $count && is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
        $i++;
    }

    return $i;
}

function nextString(array $tokens, int $i, int $count): ?string
{
    for ($j = $i + 1; $j < $count && $j < $i + 8; $j++) {
        if (is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
            return $tokens[$j][1];
        }

        if (is_string($tokens[$j]) && in_array($tokens[$j], ['{', '(', ';'], true)) {
            return null;
        }
    }

    return null;
}

/**
 * @return list<string>
 */
function traitNames(array $tokens, int $i, int $count): array
{
    $names = [];
    $buf = '';

    for ($j = $i + 1; $j < $count; $j++) {
        $t = $tokens[$j];

        if (is_string($t)) {
            if ($t === ';' || $t === '{') {
                break;
            }

            if ($t === ',') {
                $names[] = $buf;
                $buf = '';
            }

            continue;
        }

        if ($t[0] === T_STRING) {
            $buf = $t[1]; // keep only the last segment of a qualified name
        }
    }

    if ($buf !== '') {
        $names[] = $buf;
    }

    return array_values(array_filter($names));
}

/**
 * Promoted constructor parameters: `private readonly Foo $bar`.
 *
 * @return list<string>
 */
function promotedParams(array $tokens, int $i, int $count): array
{
    $props = [];
    $depth = 0;
    $promoted = false;

    for ($j = $i + 1; $j < $count; $j++) {
        $t = $tokens[$j];

        if (is_string($t)) {
            if ($t === '(') {
                $depth++;
            } elseif ($t === ')') {
                $depth--;

                if ($depth === 0) {
                    break;
                }
            } elseif ($t === ',' && $depth === 1) {
                $promoted = false;
            }

            continue;
        }

        if (in_array($t[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE, T_READONLY], true)) {
            $promoted = true;

            continue;
        }

        if ($t[0] === T_VARIABLE && $promoted && $depth === 1) {
            $props[] = ltrim($t[1], '$');
            $promoted = false;
        }
    }

    return $props;
}

/**
 * The variable in a property declaration, or null when the run turns out to
 * be a method signature (`public function foo()`) or a class constant.
 */
function propertyName(array $tokens, int $i, int $count): ?string
{
    for ($j = $i + 1; $j < $count; $j++) {
        $t = $tokens[$j];

        if (is_string($t)) {
            if (in_array($t, [';', '{', '('], true)) {
                return null;
            }

            continue;
        }

        if (in_array($t[0], [T_FUNCTION, T_CONST], true)) {
            return null;
        }

        if ($t[0] === T_VARIABLE) {
            return ltrim($t[1], '$');
        }
    }

    return null;
}

/**
 * @return list<string>
 */
function docblockProps(string $doc): array
{
    if (preg_match_all('/@property(?:-read|-write)?\s+[^\s$]*\s*\$([A-Za-z_][A-Za-z0-9_]*)/', $doc, $m) === 0) {
        return [];
    }

    return $m[1];
}

/**
 * @return list<string>
 */
function docblockMixins(string $doc): array
{
    if (preg_match_all('/@mixin\s+\\\\?([A-Za-z_][A-Za-z0-9_\\\\]*)/', $doc, $m) === 0) {
        return [];
    }

    return array_map(
        static fn (string $fqcn): string => substr($fqcn, (int) strrpos($fqcn, '\\') + 1),
        $m[1],
    );
}
