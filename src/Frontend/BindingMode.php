<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

/**
 * How a generated control binds to its backing value.
 *
 * This is a parameter of a single resolve() call rather than constructor
 * state on ControlResolver, and that is deliberate.
 *
 * LaravelAnvilServiceProvider::GENERATORS runs ViewGenerator and
 * LivewireComponentGenerator in the same pipeline, so one `anvil:forge:webapp
 * --web` run emits plain Blade forms AND Livewire components. A resolver
 * holding a binding attribute could only be correct for one of them, and a
 * container singleton would be pinned to whichever ran first — the same class
 * of bug as a singleton DocsSynchronizer pinned to v1's spec directory.
 *
 * Keeping the mode on the call site makes ControlResolver genuinely stateless
 * and therefore safe to bind as a singleton.
 */
enum BindingMode: string
{
    case Livewire = 'wire:model';
    case LivewireLive = 'wire:model.live';
    case LivewireBlur = 'wire:model.blur';
    case Blade = 'value';

    /**
     * The HTML attribute this mode writes.
     */
    public function attribute(): string
    {
        return $this->value;
    }

    /**
     * Resolve from a config string, tolerating the spellings a developer is
     * likely to write. An unrecognised value is a configuration mistake worth
     * surfacing, not a reason to silently emit plain Blade into a Livewire
     * component where two-way binding would then never fire.
     */
    public static function fromConfig(string $value): self
    {
        $canonical = strtolower(trim(str_replace(['_', ' '], '', $value)));

        return match ($canonical) {
            'wire:model', 'livewire', 'wire' => self::Livewire,
            'wire:model.live', 'livewirelive', 'live' => self::LivewireLive,
            'wire:model.blur', 'livewireblur', 'blur' => self::LivewireBlur,
            'value', 'blade', 'plain' => self::Blade,
            default => throw new \InvalidArgumentException(
                "Unknown binding mode [{$value}]. Expected one of: wire:model, ".
                'wire:model.live, wire:model.blur, value.'
            ),
        };
    }
}
