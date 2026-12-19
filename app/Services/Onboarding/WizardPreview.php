<?php

namespace App\Services\Onboarding;

use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomePreview;
use App\Services\Home\ThemeBranding;
use Illuminate\Support\Collection;

/**
 * What the sign-up steps (Branding, Categories, Store info) draw in their phone preview (card 6.11).
 * The preview reads the same values the form holds, so what the client sees is what Save stores.
 */
class WizardPreview
{
    public function __construct(private HomePreview $home) {}

    /**
     * The phone screen in the client's template with the brand colours over it, plus the CSS variables
     * the page rewrites live when a colour is picked (variable => its "on colour" variable, if any).
     *
     * @param  array{primary_color?: ?string, secondary_color?: ?string}  $brand
     * @return array{dir: string, style: string, font_url: ?string, words: array<string, string>, live: array{primary: array<string, ?string>, secondary: array<string, ?string>}}
     */
    public function screen(Tenant $tenant, array $brand = []): array
    {
        $colors = ThemeBranding::fromBasic($brand);
        $screen = $this->home->themeScreen($tenant->theme ?? Theme::default(), 'en', $colors);

        return $screen + ['live' => [
            'primary' => $this->followers($screen['style'], $colors['primary_color'] ?? null, 'primary'),
            'secondary' => $this->followers($screen['style'], $colors['secondary_color'] ?? null, 'secondary'),
        ]];
    }

    /**
     * A starter template (card 6.13) drawn as the Home screen it will give the client: the template's
     * theme with the client's brand colours, its sections filled from the client's own store (placeholders
     * where the store has nothing). Same screen shape as HomePreview::build().
     *
     * @return array{locale: string, dir: string, style: string, font_url: ?string, words: array<string, string>, sections: list<array<string, mixed>>}
     */
    public function template(Tenant $tenant, Preset $preset, ?array $brand = null): array
    {
        // The client as if on the template's theme, so the preview takes its look; nothing is saved.
        $as = (clone $tenant)->setRelation('theme', $preset->theme);

        $screen = $this->home->build($as, $preset->startingSections($as) ?? [], brand: $brand ?? ThemeBranding::brandColors($tenant));

        // The editor greys sections shoppers wouldn't see (e.g. a category list with no categories yet) and
        // labels them; here they are left out, as in the app, and fill in once the store has the content.
        $screen['sections'] = array_values(array_filter($screen['sections'], fn (array $section): bool => $section['state'] === null));

        return $screen;
    }

    /**
     * Card 8.4: what <x-template-picker> draws: every industry with a phone preview per template.
     *
     * @param  Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>  $industries  TemplateCatalog::industries()
     * @return list<array{theme: Theme, templates: list<array{preset: Preset, screen: array<string, mixed>}>}>
     */
    public function industries(Tenant $tenant, Collection $industries): array
    {
        $brand = ThemeBranding::brandColors($tenant);

        return $industries->map(fn (array $industry): array => [
            'theme' => $industry['theme'],
            'templates' => $industry['templates']->map(fn (Preset $preset): array => [
                'preset' => $preset,
                'screen' => $this->template($tenant, $preset, $brand),
            ])->all(),
        ])->all();
    }

    /**
     * The collections in the order the app will show them: the saved ones first, in their saved order,
     * then the rest in the store's order.
     *
     * @param  array<int, array<string, mixed>>  $collections  each with an 'id'
     * @param  array<int, string>  $selectedIds
     * @return array<int, array<string, mixed>>
     */
    public function orderCollections(array $collections, array $selectedIds): array
    {
        $byId = collect($collections)->keyBy('id');
        $selected = collect($selectedIds)->map(fn (string $id) => $byId->get($id))->filter();

        return $selected->concat($byId->except($selectedIds))->values()->all();
    }

    /**
     * The categories shown in the preview: the ticked collections, in list order.
     *
     * @param  array<int, array<string, mixed>>  $collections  in list order
     * @param  array<int, string>  $selectedIds
     * @return array<int, array{id: string, title: string, image_url: ?string}>
     */
    public function categories(array $collections, array $selectedIds): array
    {
        return collect($collections)
            ->filter(fn (array $collection): bool => in_array($collection['id'], $selectedIds, true))
            ->map(fn (array $collection): array => [
                'id' => $collection['id'],
                'title' => $collection['title'],
                'image_url' => $collection['image_url'] ?? null,
            ])
            ->values()
            ->all();
    }

    /**
     * The app's More tab for the contact and link fields: a row appears only when its field is filled in,
     * as in the app. The app has no screen for the address, email or phone; they are drawn as a plain
     * contact block under Help and support.
     *
     * @param  array<string, ?string>  $contact
     * @param  array<string, ?string>  $social
     * @param  array<string, ?string>  $pages
     * @return array{contact: array<string, string>, help: array<int, string>, about: bool, social: array<int, string>, privacy: bool}
     */
    public function storeInfo(array $contact, array $social, array $pages): array
    {
        return [
            'contact' => array_filter(array_intersect_key($contact, array_flip(['email', 'phone', 'address'])), 'filled'),
            'help' => array_values(array_filter([
                filled($pages['shipping_policy'] ?? null) ? 'shipping_policy' : null,
                filled($pages['return_policy'] ?? null) ? 'return_policy' : null,
            ])),
            'about' => filled($pages['about_us'] ?? null),
            'social' => array_values(array_filter(['facebook', 'instagram', 'twitter', 'tiktok'], fn (string $key): bool => filled($social[$key] ?? null))),
            'privacy' => filled($pages['privacy_policy'] ?? null),
        ];
    }

    /**
     * The theme variables that currently hold this brand colour, so the page can move them when it changes.
     *
     * @return array<string, ?string>
     */
    private function followers(string $style, ?string $color, string $name): array
    {
        if ($color === null) {
            return [];
        }

        $follow = [];

        foreach (explode('; ', $style) as $declaration) {
            [$variable, $value] = array_pad(explode(': ', $declaration, 2), 2, null);

            if ($value === null || strcasecmp($value, $color) !== 0) {
                continue;
            }

            $follow[$variable] = match (true) {
                $variable === "--yc-app-{$name}" => "--yc-app-on-{$name}",
                str_starts_with($variable, '--yc-app-role-') => '--yc-app-on-role-'.substr($variable, 14),
                default => null,
            };
        }

        return $follow;
    }
}
