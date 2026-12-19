<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Support\LocalizedText;
use Illuminate\Support\Str;

/**
 * What a client loses on screen by switching theme (card 2.3). Nothing is deleted on a switch:
 * HomeScreenService filters sections by the theme at serve time, so sections the new theme
 * does not allow (or that go over its cap for their type) are only hidden, and come back when
 * the client switches to a theme that allows them again.
 *
 * Mirrors ServedSections::visible() for type and cap; schedules are ignored here
 * because the list is about the theme, not about today's date.
 */
class ThemeSwitchPreview
{
    /** Client-facing names for section types (titles of contracts/sections/v1/*.schema.json). */
    private const TYPE_LABELS = [
        'announcement_bar' => 'Announcement bar',
        'hero' => 'Hero',
        'shop_by_category' => 'Shop by category',
        'shop_by_brand' => 'Shop by brand',
        'product_rail' => 'Product rail',
        'promo_banner' => 'Promo banner',
        'banner_pair' => 'Banner pair',
        'tile_rail' => 'Tile rail',
        'banner_grid' => 'Banner grid',
    ];

    public function __construct(private LegacyBlockConverter $converter) {}

    public static function typeLabel(string $type): string
    {
        return self::TYPE_LABELS[$type] ?? Str::of($type)->replace('_', ' ')->ucfirst()->toString();
    }

    /**
     * Sections shoppers see with the client's current theme but would not see with $to.
     * $exceptDefaultTab leaves out the default tab, for when it is about to be replaced (card 8.4:
     * a template that fills Home).
     *
     * @return list<array{tab: string, section: string, reason: string}>
     */
    public function hiddenSections(Tenant $tenant, Theme $to, bool $exceptDefaultTab = false): array
    {
        $from = $tenant->theme ?? Theme::default();

        if (! $from || $from->is($to)) {
            return [];
        }

        $hidden = [];

        foreach ($this->tabs($tenant) as [$tab, $sections, $isDefault]) {
            if ($exceptDefaultTab && $isDefault) {
                continue;
            }

            $shownNow = $this->shown($sections, $from);
            $shownAfter = $this->shown($sections, $to);

            foreach (array_diff_key($shownNow, $shownAfter) as $index => $_) {
                $section = $sections[$index];

                $hidden[] = [
                    'tab' => $tab,
                    'section' => $this->sectionName($section, $tenant->defaultLanguage()),
                    'reason' => $this->reason($section['type'], $to),
                ];
            }
        }

        return $hidden;
    }

    /**
     * The client's sections per tab, with the tab name shown in the Home screen page.
     *
     * @return list<array{0: string, 1: list<array<string, mixed>>, 2: bool}>
     */
    private function tabs(Tenant $tenant): array
    {
        $tabs = [];

        $homeTabs = HomeTab::where('tenant_id', $tenant->id)
            ->active()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        foreach ($homeTabs as $homeTab) {
            $name = $homeTab->is_default ? 'Default tab' : ($homeTab->category_title ?: ($homeTab->category_handle ?: $homeTab->name));

            $tabs[] = [$name, array_values($homeTab->sections ?? []), (bool) $homeTab->is_default];
        }

        // Same fallback as HomeScreenService: without a default tab, shoppers get the client's own banners.
        if (! $homeTabs->contains('is_default', true) && ! empty($tenant->home_layout)) {
            $tabs[] = ['Default tab', array_values($this->converter->convert($tenant->home_layout, ['tenant_id' => $tenant->id], $tenant->defaultLanguage())), true];
        }

        return $tabs;
    }

    /**
     * Indexes of the sections the theme shows: visible, of an allowed type, within its cap.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return array<int, true>
     */
    private function shown(array $sections, Theme $theme): array
    {
        $caps = [];

        foreach ($theme->allowed_sections ?? [] as $allowed) {
            $caps[$allowed['type']] = $allowed['max'] ?? null;
        }

        $counts = [];
        $shown = [];

        foreach ($sections as $index => $section) {
            $type = $section['type'] ?? null;

            if (! is_string($type) || ! array_key_exists($type, $caps) || ($section['visible'] ?? false) !== true) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;

            if ($caps[$type] !== null && $counts[$type] > $caps[$type]) {
                continue;
            }

            $shown[$index] = true;
        }

        return $shown;
    }

    private function sectionName(array $section, string $language): string
    {
        $label = self::typeLabel($section['type']);
        $props = $section['props'] ?? [];

        $title = $props['title'] ?? $props['slides'][0]['title'] ?? null;
        $title = LocalizedText::pick($title, $language);

        return is_string($title) && $title !== '' ? "{$label}: {$title}" : $label;
    }

    /** No theme names: clients read this too (card 3.22). */
    private function reason(string $type, Theme $theme): string
    {
        foreach ($theme->allowed_sections ?? [] as $allowed) {
            if ($allowed['type'] === $type) {
                $max = (int) $allowed['max'];

                return "The new industry shows up to {$max} ".self::typeLabel($type).' '.Str::plural('section', $max).' per tab';
            }
        }

        return "The new industry doesn't use ".self::typeLabel($type).' sections';
    }
}
