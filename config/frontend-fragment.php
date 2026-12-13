<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Anvil — design-system generation
|--------------------------------------------------------------------------
|
| These keys belong UNDER the existing 'web' => 'frontend' subtree in
| config/anvil.php, alongside tailwind_version, which FrontendCommand
| already reads via config('anvil.web.frontend.tailwind_version').
|
| Do not add a second top-level 'frontend' key. Two config locations for one
| concern is how anvil.* and laravel-anvil.* became a thing that needs a
| paragraph of explanation in the service provider.
|
| SHALLOW MERGE WARNING: this is the worst case for mergeConfigFrom. Any
| published config/anvil.php that already contains a 'web' key replaces that
| whole subtree, so these keys will NOT reach an existing install. That is
| why ControlResolver carries a code-side default for every key it reads,
| the same discipline SyncConfig follows for anvil.openapi.sync.*.
|
*/

return [

    'web' => [

        'frontend' => [

            /*
            | Existing key, shown for position only — do not duplicate it.
            |
            | NOTE: the Material Design 3 token stubs require Tailwind 4.
            | @theme, @utility and @source are v4 syntax; under v3 they are
            | unrecognised at-rules that PostCSS drops silently, producing a
            | stylesheet with no design tokens and no error. See
            | ControlResolver and the design-system command for the guard.
            */
            'tailwind_version' => 4,

            /*
            | Where design-system stubs are read from. Null uses StubLocator's
            | lookup order: this value, then base_path('stubs/anvil/frontend'),
            | then the package's own stubs/frontend.
            |
            | Per-file fallthrough, so overriding one component stub does not
            | mean forking the tree and inheriting every future change by hand.
            */
            'stub_path' => null,

            /*
            | Default binding attribute for generated controls.
            |
            | A DEFAULT, not a setting: ViewGenerator and
            | LivewireComponentGenerator each pass their own
            | Frontend\BindingMode to ControlResolver::resolve(), because both
            | run in the same --web pipeline and need different attributes.
            | This applies only when a caller passes none.
            |
            | Accepts: wire:model, wire:model.live, wire:model.blur, value.
            | An unrecognised value throws rather than silently emitting plain
            | Blade into a Livewire component, where binding would never fire.
            |
            | Related: FrontendCommand's --stack=blade|livewire selects the
            | stack; this selects how controls bind within it.
            */
            'binding_attribute' => 'wire:model',

            /*
            | Columns never rendered as an editable control, whatever their
            | type. Matched case-insensitively against the column name.
            */
            'omit_columns' => [
                'id',
                'uuid',
                'created_at',
                'updated_at',
                'deleted_at',
                'remember_token',
            ],

            /*
            | Base type -> control stub. Merged OVER Anvil's defaults, so only
            | additions and overrides belong here.
            |
            | The key is the type with any schema qualifier, length modifier
            | and array suffix stripped: 'core."order_status"' arrives as
            | 'order_status', 'numeric(12,2)[]' as 'numeric'.
            |
            | A foreign key resolves to 'relation-select' and an enum to
            | 'enum-select' BEFORE this map is consulted — a FK is an int4 and
            | an enum is a varchar, and neither should render as one.
            */
            'controls' => [
                // 'geometry' => 'map-picker',
                // 'interval' => 'duration',
            ],

        ],

    ],

];
