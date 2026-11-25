<?php

namespace App\Services\Welcome;

use App\Filament\Forms\Components\BenefitIconPicker;
use App\Models\Tenant;
use App\Services\Home\HomePreview;

/**
 * Data for the Welcome screens editor's phone preview: the editor's welcome/v1 document
 * (the draft, including unsaved edits) ready to draw in English or Arabic, styled by the
 * client's theme like the Home screen preview. Arabic falls back to English like the app.
 */
class WelcomePreview
{
    /** The app's own controls around the content, per language. */
    private const CONTROLS = [
        'en' => ['skip' => 'Skip', 'next' => 'Next', 'start' => 'Get started'],
        'ar' => ['skip' => 'تخطي', 'next' => 'التالي', 'start' => 'ابدأ الآن'],
    ];

    public function __construct(private HomePreview $home) {}

    /**
     * @param  array<string, mixed>  $welcome
     * @return array{locale: string, dir: string, style: string, font_url: ?string, preset: ?string, enabled: bool, controls: array<string, string>, screens: list<array<string, mixed>>}
     */
    public function build(Tenant $tenant, array $welcome, string $locale = 'en'): array
    {
        $screen = $this->home->screen($tenant, $locale);
        $locale = $screen['locale'];
        $preset = in_array($welcome['preset'] ?? null, WelcomeScreens::PRESETS, true) ? $welcome['preset'] : null;
        $t = fn (mixed $text): ?string => HomePreview::text($text, $locale);

        $stored = $preset === null ? [] : array_slice(
            array_values(array_filter(is_array($welcome['screens'] ?? null) ? $welcome['screens'] : [], 'is_array')),
            0,
            WelcomeEditor::screenCount($preset),
        );

        $screens = array_map(fn (array $item): array => [
            'image' => HomePreview::image($item['image'] ?? null),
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
            'controls' => self::CONTROLS[$locale],
            'screens' => $screens,
        ];
    }
}
