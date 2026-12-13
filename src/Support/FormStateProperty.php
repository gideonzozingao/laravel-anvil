<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

/**
 * Decides how one column becomes one Livewire form-state property.
 *
 * The rule this class exists to enforce: **form state is never scalar-typed.**
 *
 *     public int $tenant_id = null;     // fatal at class-compile time
 *     public int $tenant_id;            // "must not be accessed before initialization"
 *     public ?int $tenant_id = null;    // compiles, then TypeError on hydration
 *     public $tenant_id = null;         // correct
 *
 * The first form is the one that produced
 * "Default value for property of type int may not be null" from
 * app/Livewire/Vehicles/Form.php:15. Adding `?` fixes the fatal but not the bug:
 * an empty `<input type="number">` submits the string "", Livewire assigns it
 * straight onto the property during hydration, and `?int` rejects it with a
 * TypeError — a 500 where the operator should have seen "The tenant field is
 * required." Validation is the gate for form input; a PHP type declaration on a
 * property fed directly from an HTTP payload just converts a validation message
 * into a stack trace.
 *
 * So the type lives in a docblock, where an IDE and static analysis can still see
 * it, and coercion happens once at save time rather than on every keystroke.
 *
 * Framework-free so the decisions can be tested without booting Laravel.
 */
final readonly class FormStateProperty
{
    /**
     * Property names that collide with Livewire's own API or with what Blade
     * injects into a view. A column with one of these names cannot become a
     * plain public property.
     *
     * `rules` is the sharp one: Livewire's validation trait still honours a
     * `$rules` property, so a column called "rules" would silently become the
     * component's validation ruleset.
     *
     * @var list<string>
     */
    public const array RESERVED = ['rules', 'messages', 'validationAttributes', 'validationCustomValues', 'errors'];

    /**
     * Column names never rendered as form input.
     *
     * @var list<string>
     */
    public const array EXCLUDED = ['created_at', 'updated_at', 'deleted_at'];

    /**
     * Postgres/MySQL default expressions that are the database's job, not a form
     * default. Matched case-insensitively as a prefix of the stripped default.
     *
     * @var list<string>
     */
    private const array VOLATILE_DEFAULTS = [
        'nextval',
        'now',
        'current_timestamp',
        'current_date',
        'current_time',
        'gen_random_uuid',
        'uuid_generate_v4',
        'uuid()',
        'localtimestamp',
        'clock_timestamp',
    ];

    private function __construct(
        private string $column,
        private string $kind,
        private bool $nullable,
        private mixed $default,
        private ?string $docType,
    ) {}

    /**
     * Validation rules implied by the column, as a starting point.
     *
     * @return string[]
     *
     * @psalm-return list{'nullable'|'required', string}
     */
    public function rules(): array
    {
        $rules = [$this->nullable ? 'nullable' : 'required'];

        $rules[] = match ($this->kind) {
            'int' => 'integer',
            'float' => 'numeric',
            'bool' => 'boolean',
            'array' => 'array',
            'date' => 'date',
            'datetime' => 'date',
            default => 'string',
        };

        return $rules;
    }

    // -----------------------------------------------------------------------

    /**
     * Map a driver type name onto the handful of shapes a form control has.
     */
    private static function classify(string $type): string
    {
        $type = trim($type);

        return match (true) {
            $type === '' => 'string',
            (bool) preg_match('/^(bool|boolean|bit|tinyint\(1\))/', $type) => 'bool',
            (bool) preg_match('/^(int|integer|smallint|bigint|mediumint|tinyint|serial|bigserial|smallserial|int2|int4|int8)/', $type) => 'int',
            (bool) preg_match('/^(decimal|numeric|float|double|real|money|float4|float8)/', $type) => 'float',
            (bool) preg_match('/^(json|jsonb)/', $type) => 'array',
            (bool) preg_match('/^(_|.*\[\]$)/', $type) => 'array',
            (bool) preg_match('/^(date)$/', $type) => 'date',
            (bool) preg_match('/^(timestamp|datetime|time)/', $type) => 'datetime',
            default => 'string',
        };
    }

    private static function docType(string $kind, bool $nullable): string
    {
        $base = match ($kind) {
            'int' => 'int',
            'float' => 'float',
            'bool' => 'bool',
            'array' => 'array',
            'date', 'datetime' => 'string',
            default => 'string',
        };

        // Always union with null: an untouched form field is null regardless of
        // whether the column accepts it, and a "" from an empty input is a string
        // whatever the column's type. Claiming otherwise misleads static analysis.
        return $base.'|string|null';
    }

    /**
     * The default a *form* should start with, which is not always the column's.
     */
    private static function resolveDefault(string $kind, bool $nullable, mixed $raw): mixed
    {
        // A checkbox with a null default renders indeterminate and submits nothing;
        // an array field bound to null breaks wire:model on a repeater.
        $fallback = match ($kind) {
            'bool' => false,
            'array' => [],
            default => null,
        };

        if (! is_string($raw) || trim($raw) === '') {
            return $fallback;
        }

        if (self::isVolatile($raw)) {
            return $fallback;
        }

        $value = self::stripDefault($raw);

        if ($value === null || strcasecmp($value, 'null') === 0) {
            return $fallback;
        }

        return match ($kind) {
            'bool' => in_array(strtolower($value), ['true', 't', '1', 'yes'], true),
            'int' => preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : $fallback,
            'float' => is_numeric($value) ? (float) $value : $fallback,
            // A json default of '{}' or '[]' is still an empty form field.
            'array' => [],
            'date', 'datetime' => $fallback,
            default => $value,
        };
    }

    /**
     * Turn a driver default expression into a bare value:
     * "'active'::character varying" => "active", "0.00" => "0.00", "true" => "true".
     */
    private static function stripDefault(string $raw): ?string
    {
        $value = trim($raw);

        // Postgres appends an explicit cast to almost every default.
        $value = (string) preg_replace('/::[a-z0-9_ \[\]".]+$/i', '', $value);
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // Quoted literal, including a doubled-quote escape.
        if (strlen($value) >= 2 && $value[0] === "'" && str_ends_with($value, "'")) {
            return str_replace("''", "'", substr($value, 1, -1));
        }

        return $value;
    }

    private static function isVolatile(string $raw): bool
    {
        $value = strtolower(trim($raw));

        if ($value === '') {
            return false;
        }

        return array_any(self::VOLATILE_DEFAULTS, fn ($needle): bool => str_starts_with($value, $needle));
    }
}
