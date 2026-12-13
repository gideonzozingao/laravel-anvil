<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Frontend;

/**
 * Reports whether the design system has been generated into the application.
 *
 * This exists to close an ordering hazard. Generated views reference
 * <x-field> and <x-button>; LaravelAnvilServiceProvider::GENERATORS runs
 * ViewGenerator and LivewireComponentGenerator whether or not anvil:frontend
 * has ever run. Without the components on disk, Blade throws at RENDER time
 * rather than generation time — so the generation run reports success, the
 * files look right, and the breakage reaches whoever opens the page.
 *
 * ViewGenerator and LivewireComponentGenerator should call missing() before
 * writing and surface the result through GenerationReport; DoctorCommand
 * should call it as a standing check for an application that deleted a
 * component later.
 */
final readonly class FrontendScaffold
{
    /**
     * Components every generated form or index view depends on.
     *
     * @var list<string>
     */
    public const array REQUIRED_COMPONENTS = [
        'field', 'input', 'textarea', 'select', 'checkbox', 'toggle',
        'button', 'card', 'alert', 'table', 'th', 'td', 'empty-state',
    ];

    public function __construct(private string $componentPath) {}

    public static function make(string $resourcePath): self
    {
        return new self($resourcePath.'/views/components');
    }

    /**
     * Required components that are not on disk.
     *
     * @return list<string>
     */
    public function missing(): array
    {
        return array_values(array_filter(
            self::REQUIRED_COMPONENTS,
            fn (string $name): bool => ! is_file($this->componentPath.'/'.$name.'.blade.php'),
        ));
    }

    public function isGenerated(): bool
    {
        return $this->missing() === [];
    }

    /**
     * Whether the token stylesheet exists. Separate from the components
     * because an application may legitimately hand-maintain its own CSS while
     * still using the generated Blade primitives.
     */
    public function hasTokens(string $cssPath): bool
    {
        return is_file($cssPath.'/anvil-tokens.css');
    }

    public function message(): string
    {
        $missing = $this->missing();

        if ($missing === []) {
            return 'Frontend design system present.';
        }

        return sprintf(
            'Frontend design system incomplete — %d component(s) missing: %s. '.
            'Generated views reference these and will throw at render time, not now. '.
            'Run `php artisan anvil:frontend` first.',
            count($missing),
            implode(', ', $missing),
        );
    }
}
