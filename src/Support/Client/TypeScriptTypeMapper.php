<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Client;

use Zuqongtech\LaravelAnvil\Support\ColumnType;
use Zuqongtech\LaravelAnvil\Support\EnumColumn;

/**
 * Projects a normalised {@see ColumnType} onto a TypeScript type.
 *
 * Deliberately the only place in the client generator that knows what a
 * TypeScript type looks like. `OpenApiTypeMapper` should become its sibling —
 * same input, different projection — so a spec and a client generated from one
 * schema cannot describe different shapes.
 */
final readonly class TypeScriptTypeMapper
{
    /**
     * @param  array<string, mixed>  $column
     * @return list<string>
     */
    private function enumValues(array $column, string $raw): array
    {
        // Prefer values the detector already resolved; they account for
        // check-constraint emulation on Postgres, which is not recoverable
        // from the type string alone.
        $detected = $column['enum_values'] ?? $column['values'] ?? null;

        if (is_array($detected) && $detected !== []) {
            return array_values(array_map(strval(...), $detected));
        }

        if (class_exists(EnumColumn::class) && method_exists(EnumColumn::class, 'valuesFromType')) {
            /** @var list<string> $values */
            $values = EnumColumn::valuesFromType($raw);

            if ($values !== []) {
                return $values;
            }
        }

        // MySQL: enum('draft','published')
        if (preg_match("/enum\((.*)\)/i", $raw, $matches) === 1) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $matches[1], $found);

            return array_map(
                stripslashes(...),
                $found[1] ?? [],
            );
        }

        return [];
    }

    private function isBigInt(string $raw): bool
    {
        $type = strtolower($raw);

        return str_contains($type, 'bigint') || str_contains($type, 'bigserial');
    }
}
