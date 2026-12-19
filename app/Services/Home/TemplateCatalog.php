<?php

namespace App\Services\Home;

use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Support\Collection;

/**
 * Card 8.4: what the industry and template picker offers, the same on the sign-up Template step
 * and on Branding: industries (themes) in the order staff set, each with its ready templates
 * (active presets with content, at most Preset::MAX_ACTIVE_PER_THEME, oldest first). An industry
 * with no template is left out (card 8.1). Two queries however many industries there are.
 */
class TemplateCatalog
{
    /**
     * @return Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>
     */
    public function industries(): Collection
    {
        $themes = Theme::query()->ordered()->get();

        $templates = Preset::query()
            ->availableForThemes($themes->modelKeys())
            ->orderBy('id')
            ->get()
            ->groupBy('theme_id');

        return $themes
            ->map(function (Theme $theme) use ($templates): array {
                $own = $templates->get($theme->id, collect())->take(Preset::MAX_ACTIVE_PER_THEME)->values();
                $own->each(fn (Preset $preset) => $preset->setRelation('theme', $theme));

                return ['theme' => $theme, 'templates' => $own];
            })
            ->filter(fn (array $industry): bool => $industry['templates']->isNotEmpty())
            ->values();
    }

    /**
     * Every template offered, by id.
     *
     * @param  Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>|null  $industries
     * @return Collection<int, Preset>
     */
    public function templates(?Collection $industries = null): Collection
    {
        return ($industries ?? $this->industries())->pluck('templates')->flatten(1)->keyBy('id');
    }

    /** The offered template with this id; null for anything else (unknown, inactive, over the limit). */
    public function find(mixed $id, ?Collection $industries = null): ?Preset
    {
        return is_numeric($id) ? $this->templates($industries)->get((int) $id) : null;
    }

    /**
     * The template ticked when the picker opens: the first of $preferred still offered (e.g. the one
     * just submitted, then the client's saved choice), else the first template of the client's industry
     * (staff's choice or the default), else the first of all.
     *
     * @param  Collection<int, array{theme: Theme, templates: Collection<int, Preset>}>  $industries
     * @param  list<mixed>  $preferred
     */
    public function selected(Tenant $tenant, Collection $industries, array $preferred = []): ?Preset
    {
        $templates = $this->templates($industries);

        foreach ($preferred as $id) {
            if (is_numeric($id) && $templates->has((int) $id)) {
                return $templates->get((int) $id);
            }
        }

        $themeId = $tenant->theme_id ?? Theme::default()?->id;

        return $templates->firstWhere('theme_id', $themeId) ?? $templates->first();
    }
}
