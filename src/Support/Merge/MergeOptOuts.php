<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Merge;

/**
 * The paths three-way merge must never touch — in one place, so the list can be
 * audited.
 *
 * Three-way merge assumes a file Anvil regenerates wholesale: a base (what Anvil
 * wrote last time), a local (what is on disk) and a remote (what Anvil writes
 * now). That does not describe every file Anvil writes:
 *
 *   - ACCUMULATING files (bootstrap/providers.php, routes, the gate provider)
 *     are appended to idempotently. They hold other people's entries too, so
 *     there is no "what Anvil wrote last time" to be a base.
 *   - WRITE-ONCE files (the GraphQL root schema) are left alone after the first
 *     run on purpose.
 *   - OWNED-ELSEWHERE files (the OpenAPI spec) already have an ownership model,
 *     SpecMerger and SyncManifest. Two ownership models over one file is worse
 *     than either.
 *   - NOT-OUTPUT files (backups, Anvil's own state) are not generated code.
 *
 * Patterns are matched against project-relative, forward-slash paths:
 *
 *   *   any characters except `/`
 *   **  any characters including `/`; `**\/` also matches zero directories
 *   ?   one character except `/`
 *
 * A match is a reason, not a boolean, so a report can say WHY a file was left
 * alone. Paths only known at generation time (the configured gate provider, a
 * custom --output directory, the configured blob store) are added with with().
 */
final readonly class MergeOptOuts
{
    /** @var array<string, string> pattern => reason */
    public const array DEFAULTS = [
        'bootstrap/providers.php' => 'accumulating file: ProviderRegistrar appends entries idempotently',
        'routes/*.php' => 'accumulating file: route generators append idempotently',
        'graphql/schema.graphql' => 'written once and then left alone: hand-written queries live in it',
        '**/*.bak.*' => 'backup written by --backup, not generated output',
        '**/*.backup.*' => 'backup written by --backup, not generated output',
        'openapi/**' => 'owned by SpecMerger and SyncManifest, which track hand-authored components',
        'storage/anvil/**' => "Anvil's own state (manifest, baselines), not generated code",
        '.anvil/**' => "Anvil's own state (manifest, baselines), not generated code",
    ];

    /**
     * @param  array<string, string>  $rules  pattern => reason
     */
    private function __construct(
        private array $rules,
    ) {}

    public static function defaults(): self
    {
        return new self(self::DEFAULTS);
    }

    /**
     * A copy with one more rule. The original is unchanged.
     */
    public function with(string $pattern, string $reason): self
    {
        return new self($this->rules + [self::normalise($pattern) => $reason]);
    }

    /**
     * Why this path is opted out, or null when merge applies to it.
     */
    public function reason(string $relativePath): ?string
    {
        $path = self::normalise($relativePath);

        foreach ($this->rules as $pattern => $reason) {
            if (preg_match(self::regex((string) $pattern), $path) === 1) {
                return $reason;
            }
        }

        return null;
    }

    public function matches(string $relativePath): bool
    {
        return $this->reason($relativePath) !== null;
    }

    /**
     * Every rule, in match order. For `anvil:doctor`, docs and the audit test.
     *
     * @return array<string, string>
     */
    public function rules(): array
    {
        return $this->rules;
    }

    /**
     * Forward slashes, no leading `./` or `/`, no doubled separators.
     */
    public static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/{2,}#', '/', $path) ?? $path;

        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return ltrim($path, '/');
    }

    private static function regex(string $glob): string
    {
        $regex = '';
        $length = strlen($glob);

        for ($i = 0; $i < $length; $i++) {
            $char = $glob[$i];

            if ($char === '*') {
                if (($glob[$i + 1] ?? '') === '*') {
                    $i++;

                    if (($glob[$i + 1] ?? '') === '/') {
                        $i++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } else {
                $regex .= preg_quote($char, '~');
            }
        }

        return '~^' . $regex . '$~';
    }
}
