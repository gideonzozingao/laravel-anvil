<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

use Illuminate\Support\Str;

final class ModelMetadata
{
    public string $table;

    public string $model;

    /** Source schema (public, dbo, a MySQL database, etc.). Null when the engine has none (SQLite). */
    public ?string $schema = null;

    public array $columns = [];

    public array $foreignKeys = [];

    public array $indexes = [];

    public array $uniqueConstraints = [];

    public ?string $primaryKey = null;

    public array $compositePrimaryKey = [];

    public bool $softDeletes = false;

    public bool $timestamps = false;

    public ?array $constraintAnalysis = null;

    public array $inverseRelationships = [];

    /**
     * Relation method names, planned once and shared by every generator.
     *
     * @var array{belongsTo: array<string, string>, inverse: array<string, string>}|null
     */
    private ?array $relationNames = null;

    /** @var list<array{name: string, wanted: string, column: string, related: string}> */
    private array $relationCollisions = [];

    /**
     * Signature of the data the plan was built from. inverseRelationships is
     * filled by the relationship-map pass, which may run after this object is
     * constructed, so a stale plan must be detectable.
     */
    private ?string $relationSignature = null;

    public static function fromTable(string $table, DatabaseInspector $inspector, ?string $schema = null): self
    {
        $metadata = new self;
        $metadata->table = $table;
        $metadata->schema = $schema;
        $metadata->model = Helpers::tableToModelName($table);

        $tableMetadata = $inspector->getTableMetadata($table, $schema);

        $metadata->columns = $tableMetadata['columns'];
        $metadata->foreignKeys = $tableMetadata['foreign_keys'];
        $metadata->indexes = $tableMetadata['indexes'];
        $metadata->uniqueConstraints = $tableMetadata['unique_constraints'];
        $metadata->primaryKey = $tableMetadata['primary_key'];
        $metadata->compositePrimaryKey = $tableMetadata['composite_primary_key'];

        $columnNames = array_column($metadata->columns, 'name');
        $metadata->timestamps = in_array('created_at', $columnNames) && in_array('updated_at', $columnNames);
        $metadata->softDeletes = in_array('deleted_at', $columnNames);

        return $metadata;
    }

    // -----------------------------------------------------------------------
    // Relation naming — one plan, every generator
    // -----------------------------------------------------------------------

    /**
     * The relation method names for this model.
     *
     * Every generator that references a relation MUST read from here rather than
     * deriving a name itself. The model generator's methods, its @method
     * docblock, the API resource's whenLoaded() calls and the OpenAPI resource
     * schema properties all have to agree; three of them independently calling
     * Str::plural() is how a model ends up with two vehicleBookings() methods
     * and a resource that loads a relation which does not exist.
     *
     * Computed lazily and re-computed if inverseRelationships changes, so the
     * relationship-map pass can run before or after this is first touched.
     *
     * @return array{belongsTo: array<string, string>, inverse: array<string, string>}
     */
    public function relationNames(): array
    {
        $signature = $this->relationDataSignature();

        if ($this->relationNames === null || $this->relationSignature !== $signature) {
            $namer = RelationNamer::forModel($this);
            $plan = $namer->plan($this);

            $this->relationNames = [
                'belongsTo' => $this->sanitizeRelationNames($plan['belongsTo'] ?? []),
                'inverse' => $this->sanitizeRelationNames($plan['inverse'] ?? []),
            ];
            $this->relationCollisions = $namer->collisions();
            $this->relationSignature = $signature;
        }

        return $this->relationNames;
    }

    /**
     * @param  array<string, string>  $names
     * @return array<string, string>
     */
    private function sanitizeRelationNames(array $names): array
    {
        foreach ($names as $key => $name) {
            $names[$key] = ReservedNames::safeMethodName((string) $name);
        }

        return $names;
    }

    /**
     * The belongsTo method name for a foreign key column.
     *
     *   $meta->belongsToName('tenant_id')          // 'tenant'
     *   $meta->belongsToName('assigned_agent_id')  // 'assignedAgent'
     */
    public function belongsToName(string $column): ?string
    {
        return $this->relationNames()['belongsTo'][$column] ?? null;
    }

    /**
     * The hasMany / hasOne method name for a child table + its foreign key.
     *
     *   $meta->inverseName('vehicle_bookings', 'customer_id')
     *       // 'customerVehicleBookings'
     */
    public function inverseName(string $childTable, string $column): ?string
    {
        return $this->relationNames()['inverse'][$childTable.':'.$column] ?? null;
    }

    /**
     * Cheap fingerprint of everything the plan depends on.
     *
     * @psalm-return non-falsy-string
     */
    private function relationDataSignature(): string
    {
        return md5(serialize([
            $this->table,
            array_map(
                /**
                 * @psalm-return array<'column'|'referenced_table', mixed>
                 */
                static fn ($fk): array => is_array($fk) ? array_intersect_key($fk, array_flip(['column', 'referenced_table'])) : [],
                $this->foreignKeys,
            ),
            $this->inverseRelationships,
            array_column($this->columns, 'name'),
            config('anvil.relationships.inverse_naming'),
        ]));
    }

    // -----------------------------------------------------------------------
    // Schema qualification
    // -----------------------------------------------------------------------
}
