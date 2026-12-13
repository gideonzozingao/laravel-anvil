<?php

namespace Zuqongtech\LaravelAnvil\Support;

final class StubGenerator
{
    public function __construct(protected array $replacements = []) {}

    /**
     * Generate model stub
     */
    public function generate(): string
    {
        $stub = $this->getModelStub();

        foreach ($this->replacements as $key => $value) {
            $stub = str_replace(sprintf('{%s}', $key), $value, $stub);
        }

        return $stub;
    }

    /**
     * Get base model stub template
     *
     * @psalm-return "<?php\n\nnamespace {namespace};\n\nuse Illuminate\\Database\\Eloquent\\Model;\n{uses}\n\n{docblock}\nclass {class_name} extends Model\n{\n    /**\n     * The table associated with the model.\n     *\n     * @var string\n     *\057\n    protected $table = '{table}';\n{primary_key}\n{timestamps}\n{constraint_comments}\n{fillable}\n{hidden}\n{casts}\n{dates}\n{relationships}\n}\n"
     */
    protected function getModelStub(): string
    {
        return <<<'STUB'
<?php

namespace {namespace};

use Illuminate\Database\Eloquent\Model;
{uses}

{docblock}
class {class_name} extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = '{table}';
{primary_key}
{timestamps}
{constraint_comments}
{fillable}
{hidden}
{casts}
{dates}
{relationships}
}

STUB;
    }

    /**
     * Generate fillable array stub
     */
    public static function fillableStub(array $columns, int $indent = 1): string
    {
        if ($columns === []) {
            return '';
        }

        $indentation = str_repeat('    ', $indent);
        $innerIndent = str_repeat('    ', $indent + 1);

        $stub = "\n{$indentation}/**\n";
        $stub .= $indentation.' * The attributes that are mass assignable.
';
        $stub .= $indentation.' *
';
        $stub .= $indentation.' * @var array<int, string>
';
        $stub .= $indentation.' */
';
        $stub .= $indentation.'protected $fillable = [
';

        foreach ($columns as $column) {
            $stub .= "{$innerIndent}'{$column}',\n";
        }

        return $stub.($indentation.'];');
    }

    /**
     * Generate hidden array stub
     */
    public static function hiddenStub(array $columns, int $indent = 1): string
    {
        if ($columns === []) {
            return '';
        }

        $indentation = str_repeat('    ', $indent);
        $innerIndent = str_repeat('    ', $indent + 1);

        $stub = "\n{$indentation}/**\n";
        $stub .= $indentation.' * The attributes that should be hidden for serialization.
';
        $stub .= $indentation.' *
';
        $stub .= $indentation.' * @var array<int, string>
';
        $stub .= $indentation.' */
';
        $stub .= $indentation.'protected $hidden = [
';

        foreach ($columns as $column) {
            $stub .= "{$innerIndent}'{$column}',\n";
        }

        return $stub.($indentation.'];');
    }

    /**
     * Generate casts array stub
     */
    public static function castsStub(array $casts, int $indent = 1): string
    {
        if ($casts === []) {
            return '';
        }

        $indentation = str_repeat('    ', $indent);
        $innerIndent = str_repeat('    ', $indent + 1);

        $stub = "\n{$indentation}/**\n";
        $stub .= $indentation.' * The attributes that should be cast.
';
        $stub .= $indentation.' *
';
        $stub .= $indentation.' * @var array<string, string>
';
        $stub .= $indentation.' */
';
        $stub .= $indentation.'protected $casts = [
';

        foreach ($casts as $column => $cast) {
            $stub .= "{$innerIndent}'{$column}' => '{$cast}',\n";
        }

        return $stub.($indentation.'];');
    }

    /**
     * Generate class-level PHPDoc
     */
    public static function classDocBlock(array $properties, array $methods): string
    {
        $lines = [];

        foreach ($properties as $property) {
            $type = $property['type'] ?? 'mixed';
            $name = $property['name'];
            $comment = $property['comment'] ?? null;

            // Skip empty property definitions (used for table comments)
            if (empty($type) && empty($name)) {
                if ($comment) {
                    $lines[] = $comment;
                }

                continue;
            }

            $lines[] = $comment ? sprintf('@property %s $%s %s', $type, $name, $comment) : sprintf('@property %s $%s', $type, $name);
        }

        if ($properties !== [] && $methods !== []) {
            $lines[] = '';
        }

        foreach ($methods as $method) {
            $return = $method['return'] ?? 'mixed';
            $name = $method['name'];
            $comment = $method['comment'] ?? null;

            $lines[] = $comment ? sprintf('@method %s %s() %s', $return, $name, $comment) : sprintf('@method %s %s()', $return, $name);
        }

        if ($lines === []) {
            return '';
        }

        return Helpers::formatDocBlock($lines, 0);
    }

    /**
     * Generate primary key property stub
     */
    public static function primaryKeyStub(?string $primaryKey, int $indent = 1): string
    {
        // If null or 'id', don't add the property (use Laravel's default)
        if ($primaryKey === null || $primaryKey === 'id') {
            return '';
        }

        $indentation = str_repeat('    ', $indent);

        return "\n{$indentation}/**\n".
               ($indentation.' * The primary key for the model.
').
               ($indentation.' *
').
               ($indentation.' * @var string
').
               ($indentation.' */
').
               sprintf("%sprotected \$primaryKey = '%s';", $indentation, $primaryKey);
    }

    /**
     * Generate timestamps property stub
     */
    public static function timestampsStub(bool $timestamps, int $indent = 1): string
    {
        if ($timestamps) {
            return '';
        }

        $indentation = str_repeat('    ', $indent);

        return "\n{$indentation}/**\n".
               ($indentation.' * Indicates if the model should be timestamped.
').
               ($indentation.' *
').
               ($indentation.' * @var bool
').
               ($indentation.' */
').
               ($indentation.'public $timestamps = false;');
    }

    /**
     * Generate uses statements
     */
    public static function usesStub(array $uses): string
    {
        if ($uses === []) {
            return '';
        }

        $statements = [];
        foreach ($uses as $use) {
            $statements[] = sprintf('use %s;', $use);
        }

        return implode("\n", $statements);
    }
}
