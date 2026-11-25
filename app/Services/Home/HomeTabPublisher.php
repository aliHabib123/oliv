<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Theme;
use Illuminate\Support\Facades\DB;

/**
 * Draft → publish for home tabs.
 *
 * The editor saves to `draft_sections`; shoppers (/v1/home and /v1/home-layout) keep
 * reading the published `sections` and `layout_data` until publish() copies the draft
 * over. Only publish writes the legacy `layout_data` and bumps the home cache (the model's
 * saved hook ignores draft-only saves).
 */
class HomeTabPublisher
{
    public function __construct(
        private SectionValidator $validator,
        private GridSourceResolver $grids,
        private LegacyBlockWriter $legacy,
    ) {}

    /**
     * Stores sections as the tab's draft. A draft identical to what is published is dropped,
     * so the tab shows no unpublished changes.
     *
     * @param  list<array<string, mixed>>  $sections
     *
     * @throws InvalidSectionsException
     */
    public function saveDraft(HomeTab $tab, array $sections, Theme $theme): void
    {
        $this->validate($sections, $theme);

        $unchanged = $tab->isPublished() && $tab->editedInV2() && $sections === array_values($tab->sections ?? []);

        $tab->forceFill([
            'draft_sections' => $unchanged ? null : $sections,
            'draft_updated_at' => $unchanged ? null : now(),
        ])->save();
    }

    /**
     * Copies the draft to the published sections, after checking it again against the
     * client's current theme (it may have changed since the draft was saved). A tab's first
     * publish also shows it to shoppers. Returns false when there is no draft.
     *
     * @throws InvalidSectionsException
     */
    public function publish(HomeTab $tab, Theme $theme): bool
    {
        if (! $tab->hasDraft()) {
            return false;
        }

        $sections = array_values($tab->draft_sections);

        $this->validate($sections, $theme);

        $tenant = $tab->tenant;
        $lookup = CatalogLookup::for($tenant);

        $attributes = [
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
            // Best-effort copy for app builds that still read /v1/home-layout. Grids filled from
            // the store are resolved now, so old builds see the items as of this publish.
            'layout_data' => $this->legacy->write(
                $this->grids->resolve($sections, $tenant),
                fn (string $id): string => $lookup->decode($id),
            ),
            'draft_sections' => null,
            'draft_updated_at' => null,
            'published_at' => now(),
        ];

        if (! $tab->isPublished()) {
            $attributes['status'] = 'active';
        }

        DB::transaction(fn () => $tab->forceFill($attributes)->save());

        return true;
    }

    /**
     * Drops the draft so the editor shows the published sections again. A tab that was never
     * published has nothing to go back to, so it is removed (the category is "not set up" again).
     *
     * @return bool true when the tab was removed
     */
    public function discard(HomeTab $tab): bool
    {
        if (! $tab->isPublished()) {
            $tab->delete();

            return true;
        }

        $tab->forceFill(['draft_sections' => null, 'draft_updated_at' => null])->save();

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $sections
     *
     * @throws InvalidSectionsException
     */
    private function validate(array $sections, Theme $theme): void
    {
        $errors = $this->validator->validate($sections, $theme);

        if ($errors !== []) {
            throw new InvalidSectionsException($errors);
        }
    }
}
