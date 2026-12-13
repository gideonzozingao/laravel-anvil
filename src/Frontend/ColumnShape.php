<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

use InvalidArgumentException;

/**
 * The subset of column metadata the frontend layer needs to pick and
 * configure a control.
 *
 * Deliberately not ModelMetadata: the control layer has no business knowing
 * about Eloquent casts, relation inference or OpenAPI mapping, and depending
 * on those types here would couple view generation to every later change in
 * model generation. Build one from whatever introspection source is at hand.
 */
final readonly class ColumnShape
{
    /**
     * @param  list<string>  $enumValues
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable = false,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public array $enumValues = [],
        public ?string $foreignTable = null,
        public ?string $foreignColumn = null,
        public string|int|float|bool|null $default = null,
        public ?string $comment = null,
    ) {
        throw_if($name === '', InvalidArgumentException::class, 'A column shape requires a non-empty name.');

        throw_if($type === '', InvalidArgumentException::class, "Column [{$name}] requires a non-empty type.");
    }

    /**
     * Build from an array, tolerating the key spellings Anvil's introspection
     * paths produce (`foreign_table`, `foreignTable`, `FOREIGN-TABLE`). Same
     * normalisation contract as GenerationOptions::fromArray().
     *
     * @param  array<string, mixed>  $values
     */
    public static function fromArray(array $values): self
    {
        $normalised = self::normaliseKeys($values);

        $enumValues = $normalised['enum_values'] ?? [];
        $type = strtolower(trim((string) ($normalised['type'] ?? '')));

        // Some introspection paths report the modifier inside the type string
        // ('character varying(255)') and omit the discrete length/precision
        // keys. Recover them rather than silently dropping maxlength and step
        // from every generated control.
        $modifier = self::parseModifier($type);

        return new self(
            name: (string) ($normalised['name'] ?? ''),
            type: $type,
            nullable: (bool) ($normalised['nullable'] ?? false),
            length: self::intOrNull($normalised['length'] ?? null) ?? $modifier['length'],
            precision: self::intOrNull($normalised['precision'] ?? null) ?? $modifier['precision'],
            scale: self::intOrNull($normalised['scale'] ?? null) ?? $modifier['scale'],
            enumValues: array_values(array_map(strval(...), is_array($enumValues) ? $enumValues : [])),
            foreignTable: self::stringOrNull($normalised['foreign_table'] ?? null),
            foreignColumn: self::stringOrNull($normalised['foreign_column'] ?? null),
            default: self::scalarOrNull($normalised['default'] ?? null),
            comment: self::stringOrNull($normalised['comment'] ?? null),
        );
    }

    public function isForeignKey(): bool
    {
        return $this->foreignTable !== null && $this->foreignTable !== '';
    }

    public function isEnum(): bool
    {
        return $this->enumValues !== [];
    }

    /**
     * A human label derived from the column name. `employer_id` reads as
     * "Employer" rather than "Employer id": the user is choosing an employer,
     * not entering a numeric identifier.
     */
    public function label(): string
    {
        $base = $this->isForeignKey()
            ? preg_replace('/_id$/', '', $this->name)
            : $this->name;

        return ucfirst(trim(str_replace('_', ' ', (string) $base)));
    }

    /**
     * Pull a length, or a precision/scale pair, out of a type modifier.
     *
     * 'character varying(255)'      -> length 255
     * 'numeric(12,2)'               -> precision 12, scale 2
     * 'timestamp(3) with time zone' -> nothing; a datetime precision is not a
     * control constraint
     *
     * @return (int|null)[]
     *
     * @psalm-return array{length: int|null, precision: null, scale: null}|array{length: null, precision: int, scale: int}
     */
    private static function parseModifier(string $type): array
    {
        $none = ['length' => null, 'precision' => null, 'scale' => null];

        if (preg_match('/\(\s*(\d+)\s*(?:,\s*(\d+)\s*)?\)/', $type, $matches) !== 1) {
            return $none;
        }

        $bare = trim((string) preg_replace('/\(.*?\)/', '', $type));
        $bare = trim((string) preg_replace('/\s+(with|without)\s+time\s+zone/', '', $bare));

        if (isset($matches[2])) {
            return ['length' => null, 'precision' => (int) $matches[1], 'scale' => (int) $matches[2]];
        }

        return match ($bare) {
            'varchar', 'character varying', 'char', 'character', 'bpchar' => [
                'length' => (int) $matches[1], 'precision' => null, 'scale' => null,
            ],
            'numeric', 'decimal' => [
                'length' => null, 'precision' => (int) $matches[1], 'scale' => 0,
            ],
            default => $none,
        };
    }

    /**
     * @param  array<string, mixed>  $values
     *
     * @psalm-return array<lowercase-string, mixed>
     */
    private static function normaliseKeys(array $values): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            $canonical = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string) $key);
            $out[strtolower(str_replace(['-', ' '], '_', $canonical))] = $value;
        }

        return $out;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    private static function scalarOrNull(mixed $value): string|int|float|bool|null
    {
        return is_scalar($value) ? $value : null;
    }
}
