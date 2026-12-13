<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

/**
 * The outcome of resolving a column to a control: which stub renders it, and
 * the tokens that stub needs.
 *
 * Tokens are returned already rendered as attribute fragments (leading space
 * included, or an empty string) so a stub can interpolate them inline without
 * emitting stray or doubled whitespace into the generated Blade.
 */
final readonly class ControlDefinition
{
    /**
     * @param  array<string, string>  $tokens
     */
    public function __construct(
        public string $stub,
        public array $tokens,
    ) {}

    /**
     * @param  array<string, string>  $tokens
     */
    public function withTokens(array $tokens): self
    {
        return new self($this->stub, [...$this->tokens, ...$tokens]);
    }

    /**
     * Path of the stub relative to the frontend stub root.
     *
     * @psalm-return non-falsy-string
     */
    public function stubPath(): string
    {
        return 'controls/'.$this->stub.'.blade.php.stub';
    }
}
