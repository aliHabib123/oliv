<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\CommerceContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the /v1/home v2 payload (contracts/home/v2/home.schema.json): the client's
 * theme (with its brand colours, ThemeBranding) plus the sections shoppers should see right now.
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
     *
     * @return array{theme: array<string, mixed>, sections: list<array<string, mixed>>}|null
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
            'theme' => $cached['theme'],
            'sections' => $this->grids->resolve($this->served->visible(
                $cached['sections'],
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
            // Brand colour changes drop this cache (AppConfiguration::booted).
            'theme' => ThemeBranding::apply($theme->toContract(), ThemeBranding::brandColors($tenant)),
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
