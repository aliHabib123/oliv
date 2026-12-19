<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Theme;
use App\Services\Countries\CountryTargeting;
use Illuminate\Support\Facades\DB;

/**
 * Draft → publish for home tabs.
 *
 * The editor saves to `draft_sections`; shoppers (/v1/home) keep reading the published
 * `sections` until publish() copies the draft over. Only publish bumps the home cache (the
 * model's saved hook ignores draft-only saves).
 */
class HomeTabPublisher
{
    public function __construct(
        private SectionValidator $validator,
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
        $sections = CountryTargeting::normalizeAll(array_values($sections));

        $this->validate($sections, $theme, $tab);

        $unchanged = $tab->isPublished() && $tab->editedInV2() && $sections === array_values($tab->sections ?? []);

        $tab->forceFill([
            'draft_sections' => $unchanged ? null : $sections,
            'draft_updated_at' => $unchanged ? null : now(),
        ])->save();
    }

    /**
     * Copies the draft to the published sections, after checking it again against the
     * client's current theme (it may have changed since the draft was saved). Every
     * publish shows the tab to shoppers. Returns false when there is nothing to publish.
     *
     * @throws InvalidSectionsException
     */
    public function publish(HomeTab $tab, Theme $theme): bool
    {
        if (! $tab->hasDraft()) {
            // Card 8.8 QA: a published tab that isn't shown (hidden before 8.8 removed "Hide tab") is shown
            // again by publishing it.
            if ($tab->isPublished() && ! $tab->isLive()) {
                $tab->forceFill(['status' => 'active'])->save();

                return true;
            }

            return false;
        }

        // Card 9.3: countries the client stopped offering since the draft was saved are dropped.
        $sections = CountryTargeting::pruneAll($tab->tenant, array_values($tab->draft_sections));

        $this->validate($sections, $theme, $tab);

        $attributes = [
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
            'draft_sections' => null,
            'draft_updated_at' => null,
            'published_at' => now(),
            // Every publish shows the tab (card 8.8 QA: there is no "Hide tab" any more).
            'status' => 'active',
        ];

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
    private function validate(array $sections, Theme $theme, HomeTab $tab): void
    {
        $errors = $this->validator->validate($sections, $theme, $tab->tenant);

        if ($errors !== []) {
            throw new InvalidSectionsException($errors);
        }
    }
}
