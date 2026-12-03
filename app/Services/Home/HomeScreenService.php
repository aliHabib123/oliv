<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\Data\CommerceContext;
use App\Support\StoredImage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Builds the /v1/home v2 payload (contracts/home/v2/home.schema.json): the client's
 * theme (with its brand colours, ThemeBranding) plus the sections shoppers should see right now.
 */
class HomeScreenService
{
    public function __construct(
        private LegacyBlockConverter $converter,
        private GridSourceResolver $grids,
        private SectionValidator $validator,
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
            'sections' => $this->grids->resolve($this->visibleSections($cached['sections'], $cached['theme'], Carbon::now(), [
                'tenant_id' => $tenant->id,
                'home_tab_id' => $cached['layout_id'] ?? null,
            ]), $tenant, $context),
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
            'sections' => $this->withImages($this->storedSections($tenant, $layout), $theme, [
                'tenant_id' => $tenant->id,
                'home_tab_id' => $layout?->id,
            ]),
        ];
    }

    /**
     * Stored images (disk paths) get their full address. An image whose file is gone is left
     * out; when its section then no longer matches the contract (the image was required), the
     * section is not served, as the validator would not save it. Logged once per cache generation.
     */
    private function withImages(array $sections, Theme $theme, array $context): array
    {
        $served = [];

        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }

            $section = StoredImage::serve($section, $missing);

            if ($missing && ($errors = $this->validator->validate([$section], $theme)) !== []) {
                $this->logMissingImage($context, $section, $errors);

                continue;
            }

            $served[] = $section;
        }

        return $served;
    }

    private function logMissingImage(array $context, array $section, array $errors): void
    {
        $sectionId = is_string($section['id'] ?? null) ? $section['id'] : null;

        if (! HomeTabCache::firstNotice($context['tenant_id'], "missing_image:{$context['home_tab_id']}:{$sectionId}")) {
            return;
        }

        Log::warning('Home section not shown: an image it needs is missing from storage', [
            ...$context,
            'section_id' => $sectionId,
            'section_type' => $section['type'] ?? null,
            'errors' => array_slice(array_map(fn (array $error): string => implode('.', $error['path']).': '.$error['message'], $errors), 0, 5),
        ]);
    }

    private function storedSections(Tenant $tenant, ?HomeTab $layout): array
    {
        if ($layout) {
            return $layout->sections ?? [];
        }

        return $this->converter->convert($tenant->home_layout ?? [], ['tenant_id' => $tenant->id], $tenant->defaultLanguage());
    }

    /**
     * Visible, inside their schedule, of a type the theme allows and within its cap; order kept.
     * Sections dropped by a cap are logged (once per cache generation), never dropped silently.
     */
    private function visibleSections(array $sections, array $theme, Carbon $now, array $context): array
    {
        $caps = [];

        foreach ($theme['allowed_sections'] as $allowed) {
            $caps[$allowed['type']] = $allowed['max'];
        }

        $counts = [];
        $visible = [];

        foreach ($sections as $section) {
            $type = $section['type'] ?? null;

            if (! is_string($type) || ! array_key_exists($type, $caps) || ($section['visible'] ?? false) !== true || ! $this->inSchedule($section['schedule'] ?? null, $now)) {
                continue;
            }

            $counts[$type] = ($counts[$type] ?? 0) + 1;

            if ($caps[$type] !== null && $counts[$type] > $caps[$type]) {
                $this->logCapped($context, $section, $theme['key'], $caps[$type]);

                continue;
            }

            $visible[] = $section;
        }

        return $visible;
    }

    private function logCapped(array $context, array $section, string $themeKey, int $cap): void
    {
        $sectionId = is_string($section['id'] ?? null) ? $section['id'] : null;
        $notice = "capped:{$context['home_tab_id']}:{$sectionId}:{$themeKey}";

        if (! HomeTabCache::firstNotice($context['tenant_id'], $notice)) {
            return;
        }

        Log::warning('Home section not shown: over the theme cap for its type', [
            ...$context,
            'section_id' => $sectionId,
            'section_type' => $section['type'],
            'reason' => "theme '{$themeKey}' allows at most {$cap} {$section['type']} section(s)",
        ]);
    }

    private function inSchedule(?array $schedule, Carbon $now): bool
    {
        if ($schedule === null) {
            return true;
        }

        try {
            $startsAt = isset($schedule['starts_at']) ? Carbon::parse($schedule['starts_at']) : null;
            $endsAt = isset($schedule['ends_at']) ? Carbon::parse($schedule['ends_at']) : null;
        } catch (\Throwable) {
            return false;
        }

        return ($startsAt === null || $startsAt->lte($now)) && ($endsAt === null || $endsAt->gt($now));
    }
}
