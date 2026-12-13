<?php

declare(strict_types=1);

namespace Zuqongtech\LaravelAnvil\Support\Auth;

/**
 * The look of every generated auth screen, in one place.
 *
 * Each part used to inline its own markup, which is why login and register drifted
 * into two different input styles. Parts now ask for a field and get the same
 * ring, the same focus state, the same error treatment and the same dark-mode
 * variant every time.
 *
 * On Tailwind and dynamic classes: the accent is interpolated at GENERATION time,
 * so the file written to disk contains literal `focus:ring-indigo-600`. Tailwind's
 * scanner sees it. Never move this interpolation into the Blade runtime — a class
 * assembled from a variable at request time is invisible to the compiler and
 * silently produces an unstyled form.
 *
 * Markup targets Tailwind 3.4+ and the Alpine that ships inside Livewire 3. No
 * plugins required: @tailwindcss/forms is not assumed, which is why every control
 * carries its full ring/border set explicitly.
 */
final readonly class Ui
{
    /**
     * Accents with a full 50–950 scale in default Tailwind, so the generated
     * classes resolve without a config change.
     *
     * @var array<string, array{600: string, 500: string, 700: string}>
     */
    private const array ACCENTS = [
        'indigo' => ['600' => 'indigo-600', '500' => 'indigo-500', '700' => 'indigo-700'],
        'blue' => ['600' => 'blue-600', '500' => 'blue-500', '700' => 'blue-700'],
        'emerald' => ['600' => 'emerald-600', '500' => 'emerald-500', '700' => 'emerald-700'],
        'violet' => ['600' => 'violet-600', '500' => 'violet-500', '700' => 'violet-700'],
        'rose' => ['600' => 'rose-600', '500' => 'rose-500', '700' => 'rose-700'],
        'slate' => ['600' => 'slate-700', '500' => 'slate-600', '700' => 'slate-800'],
    ];

    /**
     * @return string[]
     *
     * @psalm-return non-empty-list<string>
     */
    public static function accents(): array
    {
        return array_keys(self::ACCENTS);
    }

    public static function supportsAccent(?string $accent): bool
    {
        return $accent !== null && array_key_exists(strtolower(trim($accent)), self::ACCENTS);
    }

    // -----------------------------------------------------------------------
    // Tokens
    // -----------------------------------------------------------------------

    // -----------------------------------------------------------------------
    // Controls
    // -----------------------------------------------------------------------

    /**
     * @psalm-return non-falsy-string
     */
    private function strengthMeter(): string
    {
        return <<<'HTML'
    <div class="mt-2" x-show="pw.length > 0" x-cloak>
        <div
            x-data="{
                get score() {
                    let s = 0;
                    if (this.pw.length >= 8) s++;
                    if (this.pw.length >= 12) s++;
                    if (/[a-z]/.test(this.pw) && /[A-Z]/.test(this.pw)) s++;
                    if (/[0-9]/.test(this.pw)) s++;
                    if (/[^A-Za-z0-9]/.test(this.pw)) s++;
                    return Math.min(s, 4);
                },
            }"
            class="flex items-center gap-2"
        >
            <div class="flex h-1.5 flex-1 gap-1" role="presentation">
                <template x-for="i in 4" :key="i">
                    <div
                        class="h-full flex-1 rounded-full transition-colors"
                        :class="i <= score
                            ? (score <= 1 ? 'bg-red-500' : score === 2 ? 'bg-amber-500' : score === 3 ? 'bg-lime-500' : 'bg-emerald-500')
                            : 'bg-gray-200 dark:bg-white/10'"
                    ></div>
                </template>
            </div>
            <span
                class="w-16 text-right text-xs font-medium text-gray-500 dark:text-gray-400"
                x-text="score <= 1 ? '{{ __('Weak') }}' : score === 2 ? '{{ __('Fair') }}' : score === 3 ? '{{ __('Good') }}' : '{{ __('Strong') }}'"
            ></span>
        </div>
        <p class="sr-only" aria-live="polite" x-text="'{{ __('Password strength') }}: ' + score + '/4'"></p>
    </div>
HTML;
    }

    // -----------------------------------------------------------------------

    /**
     * @param  array<string, string>  $replacements
     *
     * @psalm-return non-falsy-string
     */
    private function render(string $template, array $replacements): string
    {
        return rtrim(strtr($template, $replacements))."\n";
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function attributes(array $field): string
    {
        $attributes = [];

        if ($field['required'] ?? true) {
            $attributes[] = 'required';
        }

        if ($field['autofocus'] ?? false) {
            $attributes[] = 'autofocus';
        }

        foreach (['autocomplete', 'placeholder', 'inputmode'] as $key) {
            if (isset($field[$key]) && $field[$key] !== '') {
                $attributes[] = sprintf('%s="%s"', $key, htmlspecialchars((string) $field[$key], ENT_QUOTES));
            }
        }

        return implode(' ', $attributes);
    }

    private function indent(string $body, int $levels): string
    {
        $pad = str_repeat('    ', $levels);

        return implode("\n", array_map(
            static fn (string $line): string => $line === '' ? '' : $pad.$line,
            explode("\n", rtrim($body)),
        ));
    }

    /**
     * Labels land inside __('...'), so an apostrophe would close the string and
     * break the generated Blade at compile time.
     */
    private function escapeTranslation(string $text): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $text);
    }
}
