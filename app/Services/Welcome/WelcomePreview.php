<?php

namespace App\Services\Welcome;

use App\Filament\Forms\Components\BenefitIconPicker;
use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Home\HomePreview;

/**
 * Data for the Welcome screens editor's phone preview: the editor's welcome/v1 document
 * (the draft, including unsaved edits) ready to draw in one of the client's languages, styled by
 * the client's theme like the Home screen preview. A missing language falls back like the app.
 */
class WelcomePreview
{
    public function __construct(private HomePreview $home) {}

    /**
     * @param  array<string, mixed>  $welcome
     * @return array{locale: string, dir: string, grocery: bool, style: string, font_url: ?string, preset: ?string, enabled: bool, controls: array<string, string>, screens: list<array<string, mixed>>}
     */
    public function build(Tenant $tenant, array $welcome, ?string $locale = null): array
    {
        $screen = $this->home->screen($tenant, $locale);
        $locale = $screen['locale'];
        $preset = in_array($welcome['preset'] ?? null, WelcomeScreens::PRESETS, true) ? $welcome['preset'] : null;
        $t = fn (mixed $text): ?string => HomePreview::text($text, $locale, $tenant->defaultLanguage());

        $stored = $preset === null ? [] : array_slice(
            array_values(array_filter(is_array($welcome['screens'] ?? null) ? $welcome['screens'] : [], 'is_array')),
            0,
            WelcomeEditor::screenCount($preset),
        );

        $screens = array_map(fn (array $item): array => [
            // Card 9.4: the screen's picture for the language shown, else its image.
            'image' => HomePreview::picture($item, $locale),
            'title' => $t($item['title'] ?? null),
            'text' => $t($item['text'] ?? null),
            'button' => $t($item['button_label'] ?? null),
            'items' => array_map(fn (array $benefit): array => [
                'icon' => BenefitIconPicker::icon(is_string($benefit['icon'] ?? null) ? $benefit['icon'] : null),
                'title' => $t($benefit['title'] ?? null),
                'text' => $t($benefit['text'] ?? null),
            ], array_slice(array_values(array_filter(is_array($item['items'] ?? null) ? $item['items'] : [], 'is_array')), 0, WelcomeEditor::MAX_BENEFITS)),
        ], $stored);

        return [
            ...$screen,
            'preset' => $preset,
            'enabled' => ($welcome['enabled'] ?? false) === true,
            'controls' => self::controls($locale),
            'screens' => $screens,
        ];
    }

    /**
     * The app's own controls around the content (lang/{code}/storefront.php), English when the app
     * has no translation in the language.
     *
     * @return array{skip: string, next: string, start: string}
     */
    public static function controls(string $locale): array
    {
        $word = fn (string $key): string => ClientLanguages::translation("storefront.welcome.{$key}", $locale) ?? (string) __("storefront.welcome.{$key}", [], 'en');

        return ['skip' => $word('skip'), 'next' => $word('next'), 'start' => $word('button_label')];
    }
}
