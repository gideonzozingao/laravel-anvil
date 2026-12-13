<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Client;

/**
 * A TypeScript type expression.
 *
 * A value object rather than a string so nullability composes correctly:
 * building `string | null` by concatenation works until the base type is
 * itself a union, at which point `'a' | 'b' | null` needs no parentheses but
 * `(() => void) | null` does. Keeping the parts separate means the renderer
 * decides, once, rather than every call site guessing.
 */
final readonly class TsType implements \Stringable
{
    private function __construct(
        public string $base,
        public bool $nullable = false,
    ) {}

    public function render(): string
    {
        return $this->nullable ? "{$this->base} | null" : $this->base;
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->render();
    }

    private function isUnion(): bool
    {
        return str_contains($this->base, '|');
    }
}
