<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

/**
 * Single authority for the column-type -> control decision.
 *
 * Every generator that renders a form field asks this class which stub to use
 * and with what tokens. Nothing else may branch on column type when choosing
 * a control: duplicating that branching is how the decimal-as-string and
 * boolean-defaults-false rules get lost in one code path while holding in
 * another.
 *
 * Stateless with respect to binding, so it is safe as a container singleton
 * even though ViewGenerator and LivewireComponentGenerator run in the same
 * pipeline with different binding attributes. See BindingMode.
 */
final class ControlResolver
{
    /**
     * Base PostgreSQL type -> control stub name.
     *
     * Keys are matched after stripping any schema qualifier, array suffix,
     * length modifier and `with time zone` qualifier.
     *
     * @var array<string, string>
     */
    private const array DEFAULT_MAP = [
        'bool' => 'toggle',
        'boolean' => 'toggle',

        'char' => 'text',
        'bpchar' => 'text',
        'varchar' => 'text',
        'citext' => 'text',
        'uuid' => 'text',
        'inet' => 'text',

        'text' => 'textarea',
        'json' => 'textarea',
        'jsonb' => 'textarea',
        'xml' => 'textarea',

        'int2' => 'integer',
        'int4' => 'integer',
        'int8' => 'integer',
        'smallint' => 'integer',
        'integer' => 'integer',
        'bigint' => 'integer',
        'serial' => 'integer',
        'bigserial' => 'integer',

        'numeric' => 'decimal',
        'decimal' => 'decimal',
        'money' => 'decimal',
        'float4' => 'decimal',
        'float8' => 'decimal',
        'real' => 'decimal',
        'double precision' => 'decimal',

        'date' => 'date',
        'timestamp' => 'datetime',
        'timestamptz' => 'datetime',
        'time' => 'text',
        'timetz' => 'text',
    ];

    /**
     * Columns never rendered as an editable control, whatever their type.
     *
     * @var list<string>
     */
    private const array DEFAULT_OMITTED = [
        'id', 'uuid', 'created_at', 'updated_at', 'deleted_at', 'remember_token',
    ];

    /**
     * Name patterns that upgrade a plain varchar to a more specific input
     * type. Matched against the whole column name, case-insensitively.
     *
     * @var array<string, array{type: string, autocomplete: string}>
     */
    private const array INPUT_TYPE_HINTS = [
        '/^e?mail(_address)?$/' => ['type' => 'email', 'autocomplete' => 'email'],
        '/(^|_)email$/' => ['type' => 'email', 'autocomplete' => 'email'],
        '/(^|_)password$/' => ['type' => 'password', 'autocomplete' => 'new-password'],
        '/(^|_)(url|website)$/' => ['type' => 'url', 'autocomplete' => 'url'],
        '/(^|_)(phone|mobile|msisdn)(_number)?$/' => ['type' => 'tel', 'autocomplete' => 'tel'],
    ];

    /** @var array<string, string> */
    private array $map;

    /** @var list<string> */
    private readonly array $omitted;

    /**
     * @param  array<string, string>  $map  overrides merged over DEFAULT_MAP
     * @param  list<string>  $omitted
     */
    public function __construct(
        array $map = [],
        array $omitted = [],
        private readonly BindingMode $defaultBinding = BindingMode::Livewire,
    ) {
        $this->map = [...self::DEFAULT_MAP, ...array_change_key_case($map)];
        $this->omitted = $omitted === [] ? self::DEFAULT_OMITTED : array_values($omitted);
    }

    /**
     * Build from the `anvil.frontend` config subtree.
     *
     * Every value has a code-side default here, for the same reason
     * SyncConfig carries defaults for anvil.openapi.sync.*: mergeConfigFrom is
     * shallow, so once a published config/anvil.php contains a `frontend` key,
     * later additions underneath it will NOT fall back to the package file.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $normalised = [];

        foreach ($config as $key => $value) {
            $canonical = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string) $key);
            $normalised[strtolower(str_replace(['-', ' '], '_', $canonical))] = $value;
        }

        /** @var array<string, string> $map */
        $map = is_array($normalised['controls'] ?? null) ? $normalised['controls'] : [];

        /** @var list<string> $omitted */
        $omitted = is_array($normalised['omit_columns'] ?? null) ? $normalised['omit_columns'] : [];

        $binding = $normalised['binding_attribute'] ?? null;

        return new self(
            map: $map,
            omitted: $omitted,
            defaultBinding: is_string($binding) && $binding !== ''
                ? BindingMode::fromConfig($binding)
                : BindingMode::Livewire,
        );
    }

    public function defaultBinding(): BindingMode
    {
        return $this->defaultBinding;
    }

    /**
     * True when the column should not appear in a generated form at all.
     */
    public function isOmitted(ColumnShape $column): bool
    {
        return in_array(strtolower($column->name), array_map(strtolower(...), $this->omitted), true);
    }

    /**
     * Resolve a column to its control and the tokens that render it.
     *
     * @param  string  $bindingPath  the property path, e.g. 'form.email'
     * @param  BindingMode|null  $binding  pass explicitly from the calling
     *                                     generator; omitting it falls back to
     *                                     the configured default, which is
     *                                     only correct when one generator is
     *                                     running
     */
    public function resolve(
        ColumnShape $column,
        string $bindingPath,
        ?BindingMode $binding = null,
    ): ControlDefinition {
        $stub = $this->stubFor($column);

        return new ControlDefinition(
            $stub,
            $this->tokensFor($stub, $column, $bindingPath, $binding ?? $this->defaultBinding),
        );
    }

    private function stubFor(ColumnShape $column): string
    {
        // Relation and enum both outrank the base type: a foreign key is an
        // int4 and an enum is a varchar, but neither should render as one.
        if ($column->isForeignKey()) {
            return 'relation-select';
        }

        if ($column->isEnum()) {
            return 'enum-select';
        }

        return $this->map[$this->baseType($column->type)] ?? 'text';
    }

    /**
     * Reduce a PostgreSQL type to the key used in the map.
     *
     * 'core."order_status"'         -> 'order_status'
     * 'character varying(255)'      -> 'varchar'
     * 'timestamp(3) with time zone' -> 'timestamptz'
     * 'numeric(12,2)[]'             -> 'numeric'
     */
    private function baseType(string $type): string
    {
        $type = strtolower(trim($type));
        $type = str_replace(['"', '[]'], '', $type);

        if (str_contains($type, '.')) {
            $type = substr($type, (int) strrpos($type, '.') + 1);
        }

        $withTimeZone = str_contains($type, 'with time zone');

        $type = (string) preg_replace('/\(.*?\)/', '', $type);
        $type = (string) preg_replace('/\s+(with|without)\s+time\s+zone/', '', $type);
        $type = trim($type);

        $type = match ($type) {
            'character varying' => 'varchar',
            'character' => 'bpchar',
            default => $type,
        };

        if ($withTimeZone && $type === 'timestamp') {
            return 'timestamptz';
        }

        if ($withTimeZone && $type === 'time') {
            return 'timetz';
        }

        return $type;
    }

    /**
     * @return array<string, string>
     */
    private function tokensFor(
        string $stub,
        ColumnShape $column,
        string $bindingPath,
        BindingMode $binding,
    ): array {
        $required = ! $column->nullable && $column->default === null;

        $hint = $column->comment !== null
            ? ' hint="'.$this->escapeAttribute($column->comment).'"'
            : '';

        $tokens = [
            'FIELD_NAME' => $column->name,
            'FIELD_LABEL' => $this->escapeAttribute($column->label()),
            'BINDING' => $binding->attribute().'="'.$bindingPath.'"',
            'REQUIRED_ATTR' => $required ? ' required' : '',
            'HINT_ATTR' => $hint,
            'HINT_PROP' => $hint,
        ];

        return [...$tokens, ...$this->stubSpecificTokens($stub, $column)];
    }

    /**
     * @return array<string, string>
     */
    private function stubSpecificTokens(string $stub, ColumnShape $column): array
    {
        return match ($stub) {
            'text' => [
                'INPUT_TYPE' => $this->inputTypeFor($column)['type'],
                'MAXLENGTH_ATTR' => $column->length !== null ? ' maxlength="'.$column->length.'"' : '',
                'AUTOCOMPLETE_ATTR' => ($hint = $this->inputTypeFor($column)['autocomplete']) !== ''
                    ? ' autocomplete="'.$hint.'"'
                    : '',
            ],

            'textarea' => [
                'ROWS' => $this->rowsFor($column),
                'MAXLENGTH_ATTR' => $column->length !== null ? ' maxlength="'.$column->length.'"' : '',
            ],

            'integer' => [
                'MIN_ATTR' => $this->integerMin($column),
                'MAX_ATTR' => $this->integerMax($column),
            ],

            'decimal' => [
                'PRECISION' => (string) ($column->precision ?? 0),
                'SCALE' => (string) ($column->scale ?? 0),
            ],

            'enum-select' => [
                'OPTIONS_EXPRESSION' => $this->enumOptionsExpression($column),
                'PLACEHOLDER' => 'Select '.strtolower($column->label()),
            ],

            'relation-select' => [
                'OPTIONS_EXPRESSION' => '$'.$this->optionsPropertyName($column),
                'PLACEHOLDER' => 'Select '.strtolower($column->label()),
                'RELATED_TABLE' => (string) $column->foreignTable,
                'RELATED_COLUMN' => $column->foreignColumn ?? 'id',
            ],

            default => [],
        };
    }

    /**
     * @return array{type: string, autocomplete: string}
     */
    private function inputTypeFor(ColumnShape $column): array
    {
        foreach (self::INPUT_TYPE_HINTS as $pattern => $result) {
            if (preg_match($pattern, strtolower($column->name)) === 1) {
                return $result;
            }
        }

        return ['type' => 'text', 'autocomplete' => ''];
    }

    private function rowsFor(ColumnShape $column): string
    {
        if ($column->length !== null && $column->length <= 255) {
            return '2';
        }

        return in_array($this->baseType($column->type), ['json', 'jsonb', 'xml'], true) ? '8' : '4';
    }

    private function integerMin(ColumnShape $column): string
    {
        return match ($this->baseType($column->type)) {
            'int2', 'smallint' => ' min="-32768"',
            'serial', 'bigserial' => ' min="1"',
            default => '',
        };
    }

    private function integerMax(ColumnShape $column): string
    {
        return match ($this->baseType($column->type)) {
            'int2', 'smallint' => ' max="32767"',
            default => '',
        };
    }

    /**
     * Enum members are baked into the view as a literal array. They come from
     * the database type, so regeneration is the only correct way to change
     * them; a runtime lookup would hide an ALTER TYPE behind a cache.
     *
     * Emits a literal `=>`: this lands inside a bound Blade attribute
     * (:options="[...]") which is parsed as PHP, so an HTML entity here is a
     * parse error at render time.
     */
    private function enumOptionsExpression(ColumnShape $column): string
    {
        $pairs = [];

        foreach ($column->enumValues as $value) {
            $label = ucfirst(str_replace('_', ' ', $value));
            $pairs[] = "'".addslashes($value)."' => '".addslashes($label)."'";
        }

        return '['.implode(', ', $pairs).']';
    }

    private function optionsPropertyName(ColumnShape $column): string
    {
        $base = (string) preg_replace('/_id$/', '', $column->name);
        $camel = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $base))));

        return $camel.'Options';
    }

    private function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
