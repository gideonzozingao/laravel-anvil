<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support;

use InvalidArgumentException;
use Livewire\Livewire;

/**
 * The front-end stack the web scaffold targets: --stack=blade|livewire.
 *
 * Exists as a value object rather than a bare string because four different
 * places have to agree on the answer — the command's validation, the generation
 * plan printed before the run, the orchestrator's generator selection, and the
 * view set written to disk. A string literal compared with === in four files is
 * how "livewire" silently falls through to the Blade path.
 */
final readonly class WebStack implements \Stringable
{
    public const string BLADE = 'blade';

    public const string LIVEWIRE = 'livewire';

    /**
     * Artifact keys the orchestrator should run per stack. Shared keys first so a
     * diff between the two lists reads as "what Livewire adds".
     */
    private const array GENERATORS = [
        self::BLADE => [
            'web-controller',
            'web-routes',
            'web-views',
        ],
        self::LIVEWIRE => [
            'web-controller',
            'web-routes',
            'web-views',
            'livewire-form',
            'livewire-table',
        ],
    ];

    /**
     * Blade files written per stack.
     *
     * With Livewire, create/edit become three-line wrappers around
     * <livewire:...> and the field markup moves into the component's own view —
     * so _form is NOT written, and writing it anyway leaves a stale partial that
     * looks authoritative.
     */
    private const array VIEWS = [
        self::BLADE => ['index', 'create', 'edit', 'show', '_form'],
        self::LIVEWIRE => ['index', 'create', 'edit', 'show'],
    ];

    private function __construct(private string $value) {}

    /**
     * @return string[]
     *
     * @psalm-return list{'blade', 'livewire'}
     */
    public static function all(): array
    {
        return [self::BLADE, self::LIVEWIRE];
    }

    /**
     * Build from a raw option value.
     *
     * @throws InvalidArgumentException when the value is not a known stack
     */
    public static function make(?string $value, string $fallback = self::BLADE): self
    {
        $normalized = self::normalize($value);

        $normalized ??= self::normalize($fallback);

        if ($normalized === null) {
            throw new InvalidArgumentException(sprintf(
                'Unknown web stack "%s". Expected one of: %s.',
                (string) $value,
                implode(', ', self::all()),
            ));
        }

        return new self($normalized);
    }

    /**
     * Lenient normalisation, or null when unrecognised. Accepts the aliases
     * people actually type.
     *
     * @psalm-return 'blade'|'livewire'|null
     */
    public static function normalize(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return null;
        }

        return match ($value) {
            'blade', 'plain', 'none', 'html' => self::BLADE,
            'livewire', 'lw', 'wire', 'livewire3' => self::LIVEWIRE,
            default => null,
        };
    }

    public function value(): string
    {
        return $this->value;
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }

    public function isLivewire(): bool
    {
        return $this->value === self::LIVEWIRE;
    }

    public function label(): string
    {
        return $this->isLivewire()
            ? 'Livewire components, Blade wrappers and web routes'
            : 'controllers, Blade views and web routes';
    }

    /**
     * @return string[]
     *
     * @psalm-return list{0: 'index', 1: 'create', 2: 'edit', 3: 'show', 4?: '_form'}
     */
    public function views(): array
    {
        return self::VIEWS[$this->value];
    }

    // -----------------------------------------------------------------------
    // Availability
    // -----------------------------------------------------------------------

    /**
     * Composer package required for this stack, if any.
     *
     * @psalm-return 'livewire/livewire'|null
     */
    public function requiredPackage(): ?string
    {
        return $this->isLivewire() ? 'livewire/livewire' : null;
    }

    public function isAvailable(): bool
    {
        return ! $this->isLivewire() || class_exists(Livewire::class);
    }

    /**
     * Message to print when the stack was requested but its package is missing.
     * Better to say so before writing a directory of components that fatal on
     * the first request.
     *
     * @psalm-return non-empty-string
     */
    public function unavailableMessage(): string
    {
        return sprintf(
            'The livewire stack requires %s. Install it first: composer require %s',
            (string) $this->requiredPackage(),
            (string) $this->requiredPackage(),
        );
    }

    // -----------------------------------------------------------------------
    // Livewire naming
    // -----------------------------------------------------------------------
}
