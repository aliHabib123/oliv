<?php

namespace App\Services\Home;

use App\Enums\HomeLayoutMode;
use App\Models\HomeTab;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Card 8.8: the one place a client's Home layout changes (one Home screen for everyone, or a Home screen
 * per top-level category with tabs), from the Home screen editor's dialog and from Store details >
 * Top-level categories.
 *
 * A switch is a draft. Nothing reaches shoppers until the client publishes:
 * - the choice (tenants.home_layout_mode) changes straight away, so the editor follows it;
 * - the layout shoppers had is pinned in tenants.published_home_layout_mode, so /v1/home keeps serving
 *   it (HomeLayoutMode::served());
 * - publishLayout() clears the pin once the new layout has content to show: the Home is published (one
 *   Home), or every top-level category has a published tab (tabs). So the app never shows a tab bar whose
 *   tabs have nothing to show, and never loses tabs before the Home that replaces them is published.
 *
 * Content is never deleted. Tabs → one Home copies the tab the client keeps into the Home's draft; the
 * other tabs stay as they are and come back when the client switches to tabs again. One Home → tabs fills
 * each new tab's draft with a copy of the Home or the template for that category.
 */
class HomeLayoutSwitch
{
    /** What a tab starts with when switching to tabs. */
    public const START_KEEP = 'keep';

    public const START_COPY = 'copy';

    public const START_TEMPLATE = 'template';

    public function __construct(private StarterHome $starter) {}

    /**
     * Changes the client's choice, keeping what shoppers see until the client publishes. No content
     * changes: Store details uses this as it is; the editor's dialogs go through toSingle() / toPerCategory().
     *
     * $draft false (the sign-up step, before the client has an app in shoppers' hands) applies the choice
     * to the served layout straight away.
     *
     * @return bool whether the choice changed
     */
    public function choose(Tenant $tenant, HomeLayoutMode $to, bool $draft = true): bool
    {
        $theme = HomeLayoutChoice::theme($tenant);
        $from = HomeLayoutMode::for($tenant, $theme);
        $stored = HomeLayoutChoice::toStore($tenant, $to);

        if ($from === $to) {
            // Same layout, maybe stored differently (null = the industry default): keep it tidy.
            if ($tenant->home_layout_mode !== $stored) {
                $tenant->update(['home_layout_mode' => $stored]);
            }

            return false;
        }

        $served = HomeLayoutMode::served($tenant, $theme);

        $tenant->forceFill([
            'home_layout_mode' => $stored,
            // Back to what shoppers already see: nothing waits to be published. Otherwise keep it pinned.
            'published_home_layout_mode' => ! $draft || $served === $to ? null : $served,
        ])->save();

        return true;
    }

    /**
     * Tabs → one Home. The kept tab's content becomes the Home's draft; null (or the Home itself) keeps the
     * Home as it is. Every other tab is left as it is.
     */
    public function toSingle(Tenant $tenant, ?HomeTab $keep): void
    {
        DB::transaction(function () use ($tenant, $keep): void {
            $this->choose($tenant, HomeLayoutMode::Single);

            if ($keep !== null && $keep->tenant_id === $tenant->id && $keep->category_handle !== null) {
                $this->fillDraft($tenant, null, $keep->editorSections() ?? []);
            }
        });
    }

    /**
     * One Home → tabs. $starts says, per category handle, what its tab starts with: a copy of the current
     * Home, the template for that category, or (for a tab the client made before) what it has. A category
     * without an answer keeps its tab, else gets a copy of the Home.
     *
     * @param  list<array{handle: string, title: string, gid: string|null}>  $categories
     * @param  array<string, string>  $starts
     */
    public function toPerCategory(Tenant $tenant, array $categories, array $starts): void
    {
        DB::transaction(function () use ($tenant, $categories, $starts): void {
            $this->choose($tenant, HomeLayoutMode::PerCategory);

            $home = HomeTab::where('tenant_id', $tenant->id)->default()->first();
            $homeSections = $home?->editorSections() ?? [];
            $tabs = HomeTab::forTopCategories($tenant->id, $categories);

            foreach ($categories as $category) {
                $tab = $tabs[$category['handle']] ?? null;
                $start = $starts[$category['handle']] ?? self::defaultStart($tab);

                $sections = match ($start) {
                    self::START_COPY => $homeSections,
                    self::START_TEMPLATE => $this->starter->forCategory($tenant, $category) ?? [],
                    default => null,
                };

                // "Keep" on a tab that was never made starts it as a copy of the Home.
                if ($sections === null && ! $tab?->hasContent()) {
                    $sections = $homeSections;
                }

                if ($sections !== null) {
                    $this->fillDraft($tenant, $category, $sections);
                } else {
                    $tab->followCategory($category);
                }
            }
        });
    }

    /** The answer a tab starts with in the dialog: keep what the client made, else copy the Home. */
    public static function defaultStart(?HomeTab $tab): string
    {
        return $tab?->hasContent() ? self::START_KEEP : self::START_COPY;
    }

    /**
     * Publishes the client's new layout when it has content to show (see the class doc). Called after the
     * client publishes in the Home screen editor, with their top-level categories as read from the store
     * (never a list from a store outage: that could publish tabs early).
     *
     * @param  list<array{handle: string, title?: string, gid: string|null}>  $categories
     * @return bool whether shoppers now see a different layout
     */
    public function publishLayout(Tenant $tenant, array $categories): bool
    {
        if (! $this->pending($tenant) || ! $this->ready($tenant, $categories)) {
            return false;
        }

        $tenant->forceFill(['published_home_layout_mode' => null])->save();

        return true;
    }

    /** Whether shoppers still see the layout the client switched away from. */
    public function pending(Tenant $tenant): bool
    {
        $theme = HomeLayoutChoice::theme($tenant);

        return HomeLayoutMode::served($tenant, $theme) !== HomeLayoutMode::for($tenant, $theme);
    }

    /**
     * Whether the client's chosen layout has content for shoppers (contentPublished() for their choice).
     *
     * @param  list<array{handle: string, title?: string, gid: string|null}>  $categories
     */
    public function ready(Tenant $tenant, array $categories): bool
    {
        return $this->contentPublished($tenant, HomeLayoutMode::for($tenant, HomeLayoutChoice::theme($tenant)), $categories);
    }

    /**
     * The one rule for "this Home layout has published content", used to publish a switch (ready()) and by
     * the Setup step "Publish your Home screen" (SetupChecklist), with the same top-level categories
     * (TopLevelTabs): one Home: the Home is published; a Home per top-level category: every top-level
     * category has a published tab. Without any top-level category the app shows the Home, so the Home
     * must be published. "Published" is HomeTab::isLive() (published and shown).
     *
     * @param  list<array{handle: string, title?: string, gid: string|null}>  $categories
     */
    public function contentPublished(Tenant $tenant, HomeLayoutMode $mode, array $categories): bool
    {
        if ($mode === HomeLayoutMode::Single || $categories === []) {
            return HomeTab::where('tenant_id', $tenant->id)->default()->live()->exists();
        }

        return $this->publishedTabs($tenant, $categories) === count($categories);
    }

    /**
     * How many of these top-level categories have a published tab (matched as HomeTab::forTopCategories()).
     *
     * @param  list<array{handle: string, title?: string, gid: string|null}>  $categories
     */
    public function publishedTabs(Tenant $tenant, array $categories): int
    {
        return count(array_filter(HomeTab::forTopCategories($tenant->id, $categories), fn (HomeTab $tab): bool => $tab->isLive()));
    }

    /**
     * Puts sections in a tab's draft: the Home ($category null) or a category's tab. A tab created here is
     * hidden from shoppers and unpublished until it is published (HomeTabPublisher).
     *
     * @param  array{handle: string, title: string, gid: string|null}|null  $category
     * @param  list<array<string, mixed>>  $sections
     */
    public function fillDraft(Tenant $tenant, ?array $category, array $sections): HomeTab
    {
        $tab = $category === null
            ? HomeTab::where('tenant_id', $tenant->id)->default()->first()
            : HomeTab::forTopCategory($tenant->id, $category);
        $sections = array_values($sections);

        if ($tab !== null) {
            if ($category !== null) {
                $tab->followCategory($category);
            }

            // A draft equal to what shoppers see is no change.
            $unchanged = $tab->isPublished() && $tab->editedInV2() && $sections === array_values($tab->sections ?? []);

            $tab->forceFill([
                'draft_sections' => $unchanged ? null : $sections,
                'draft_updated_at' => $unchanged ? null : now(),
            ])->save();

            return $tab;
        }

        return HomeTab::create([
            'tenant_id' => $tenant->id,
            'is_default' => $category === null,
            'category_handle' => $category['handle'] ?? null,
            'category_gid' => $category['gid'] ?? null,
            'category_title' => $category['title'] ?? null,
            'name' => $category['title'] ?? 'Default tab',
            'sections' => [],
            'sections_source' => HomeTab::SOURCE_V2,
            'status' => 'inactive',
            'published_at' => null,
            'draft_sections' => $sections,
            'draft_updated_at' => now(),
        ]);
    }
}
