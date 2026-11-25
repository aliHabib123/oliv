<?php

namespace App\Services\Home;

use App\Models\HomeLayout;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Builds the /v1/home v2 payload (contracts/home/v2/home.schema.json): the client's
 * theme plus the sections shoppers should see right now.
 */
class HomeScreenService
{
    public function __construct(private LegacyLayoutConverter $converter) {}

    /**
     * @return array{theme: array<string, mixed>, sections: list<array<string, mixed>>}|null
     */
    public function build(Tenant $tenant, ?string $categoryHandle = null): ?array
    {
        $layoutId = HomeLayoutCache::categoryLayoutId($tenant->id, $categoryHandle);

        $cached = Cache::remember(
            HomeLayoutCache::key($tenant->id, 'v2', $layoutId),
            HomeLayoutCache::TTL,
            fn () => $this->load($tenant, $layoutId),
        );

        if ($cached === null) {
            return null;
        }

        return [
            'theme' => $cached['theme'],
            'sections' => $this->visibleSections($cached['sections'], $cached['theme'], Carbon::now(), [
                'tenant_id' => $tenant->id,
                'home_layout_id' => $cached['layout_id'] ?? null,
            ]),
        ];
    }

    private function load(Tenant $tenant, ?int $layoutId): ?array
    {
        $theme = $tenant->theme ?? Theme::default();

        if (! $theme) {
            return null;
        }

        $layout = ($layoutId ? HomeLayout::where('tenant_id', $tenant->id)->active()->find($layoutId) : null)
            ?? HomeLayout::where('tenant_id', $tenant->id)->default()->active()->first();

        return [
            'theme' => $theme->toContract(),
            'layout_id' => $layout?->id,
            'sections' => $this->storedSections($tenant, $layout),
        ];
    }

    private function storedSections(Tenant $tenant, ?HomeLayout $layout): array
    {
        if ($layout) {
            return $layout->sections ?? $this->converter->convert($layout->layout_data ?? [], [
                'tenant_id' => $tenant->id,
                'home_layout_id' => $layout->id,
            ]);
        }

        return $this->converter->convert($tenant->home_layout ?? [], ['tenant_id' => $tenant->id]);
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
        $notice = "capped:{$context['home_layout_id']}:{$sectionId}:{$themeKey}";

        if (! HomeLayoutCache::firstNotice($context['tenant_id'], $notice)) {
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
