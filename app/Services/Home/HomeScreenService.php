<?php

namespace App\Services\Home;

use App\Enums\HomeLayoutMode;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Countries\CountryTargeting;
use App\Support\StoredImage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the /v1/home v2 payload (contracts/home/v2/home.schema.json): the client's
 * theme (with its brand colours, ThemeBranding), its Home layout (one Home or a Home per top-level
 * category, HomeLayoutMode) plus the sections shoppers should see right now.
 */
class HomeScreenService
{
    public function __construct(
        private LegacyBlockConverter $converter,
        private GridSourceResolver $grids,
        private ServedSections $served,
    ) {}

    /**
     * Grids with an automatic source are resolved per request (shopper language and country)
     * into concrete items; the store reads behind them are cached per client like /v1/catalog.
     * Sections limited to other countries (card 9.3) are dropped per request too, so the cached
     * entry is the same for every country and never carries one country's Home to another.
     *
     * @return array{home_layout: string, theme: array<string, mixed>, sections: list<array<string, mixed>>}|null
     */
    public function build(Tenant $tenant, ?string $categoryHandle = null, ?CommerceContext $context = null): ?array
    {
        $layoutId = HomeTabCache::categoryTabId($tenant->id, $categoryHandle);

        $cached = Cache::remember(
            HomeTabCache::key($tenant->id, 'v2', $layoutId),
            HomeTabCache::TTL,
            fn () => $this->load($tenant, $layoutId),
        );

        if ($cached === null) {
            return null;
        }

        return [
            'home_layout' => $cached['home_layout'],
            'theme' => $cached['theme'],
            'sections' => $this->grids->resolve($this->served->visible(
                // Card 9.4 QA: never a picture "for" the default language (it is the image).
                StoredImage::withoutPicturesIn(CountryTargeting::filter($tenant, $cached['sections'], $context?->country), $tenant->defaultLanguage()),
                $cached['theme'],
                Carbon::now(),
                ['tenant_id' => $tenant->id, 'home_tab_id' => $cached['layout_id'] ?? null],
                $cached['layout_id'] ?? null,
                fn (string $notice): bool => HomeTabCache::firstNotice($tenant->id, $notice),
            ), $tenant, $context),
        ];
    }

    private function load(Tenant $tenant, ?int $layoutId): ?array
    {
        $theme = $tenant->theme ?? Theme::default();

        if (! $theme) {
            return null;
        }

        $layout = ($layoutId ? HomeTab::where('tenant_id', $tenant->id)->active()->find($layoutId) : null)
            ?? HomeTab::where('tenant_id', $tenant->id)->default()->active()->first();

        return [
            // The layout shoppers see: the published one while a switch is a draft (card 8.8), else the client's
            // choice. Changes to either drop this cache (Tenant::booted), as does the theme default (Theme::booted).
            'home_layout' => HomeLayoutMode::served($tenant, $theme)->value,
            // Brand colour changes drop this cache (AppConfiguration::booted).
            'theme' => ThemeBranding::themeFor($tenant),
            'layout_id' => $layout?->id,
            'sections' => $this->served->withImages(
                $this->storedSections($tenant, $layout),
                $theme,
                ['tenant_id' => $tenant->id, 'home_tab_id' => $layout?->id],
                $layout?->id,
                fn (string $notice): bool => HomeTabCache::firstNotice($tenant->id, $notice),
            ),
        ];
    }

    private function storedSections(Tenant $tenant, ?HomeTab $layout): array
    {
        if ($layout) {
            return $layout->sections ?? [];
        }

        return $this->converter->convert($tenant->home_layout ?? [], ['tenant_id' => $tenant->id], $tenant->defaultLanguage());
    }
}
