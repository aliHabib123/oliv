<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use App\Services\CategorySyncService;

/**
 * Card 8.8: the Home screen tabs a client has with "A Home screen for each top-level category": one per
 * top-level category, in the client's order (the categories they chose on Top-level categories, card 8.7),
 * named as shoppers see the category, never by its collection handle.
 *
 * The store's category menu is what the app shows; the client's saved choice (StoreCategories::selection())
 * orders it and leaves out anything they didn't choose. When the store can't be read, the tabs come from
 * the client's saved tabs for their chosen categories. Tabs of categories that are no longer top-level
 * aren't listed; their content is kept (staff see it on the Client page).
 */
class TopLevelTabs
{
    public function __construct(
        private CategorySyncService $categories,
        private StoreCategories $storeCategories,
    ) {}

    /**
     * store_read is false when the store couldn't be read: the list then comes from saved tabs.
     *
     * @return array{categories: list<array{handle: string, title: string, gid: string|null}>, store_read: bool}
     */
    public function for(Tenant $tenant): array
    {
        $chosen = $this->storeCategories->selection($tenant);
        $menu = null;

        if (! HomeStoreHealth::isDown($tenant->id)) {
            try {
                $menu = HomeStoreHealth::read(fn () => $this->categories->menuCategories($tenant));
            } catch (\Throwable $exception) {
                // An outage marks the store down for a while; any other failure reads as "no categories".
                $menu = HomeStoreHealth::failed($tenant->id, $exception, ['while' => 'loading home screen tabs']) ? null : [];
            }
        }

        $saved = HomeTab::where('tenant_id', $tenant->id)->whereNotNull('category_handle')
            ->get(['category_handle', 'category_title', 'category_gid']);

        if ($menu === null) {
            return ['categories' => $this->fromSavedTabs($saved->all(), $chosen), 'store_read' => false];
        }

        $titles = $saved->pluck('category_title', 'category_handle');
        $menu = array_map(fn (array $category): array => [
            'handle' => $category['handle'],
            'title' => self::title($category['title'] ?? null, $titles[$category['handle']] ?? null),
            'gid' => $category['gid'] ?? null,
        ], $menu);

        return ['categories' => $this->inChosenOrder($menu, $chosen), 'store_read' => true];
    }

    /**
     * Handles of the client's top-level categories, for code that only needs to know which tabs count.
     *
     * @param  list<array{handle: string}>  $categories
     * @return list<string>
     */
    public static function handles(array $categories): array
    {
        return array_values(array_column($categories, 'handle'));
    }

    /**
     * The menu's categories the client chose, in their order; the whole menu while they haven't chosen
     * (or when none of their choices is in the menu, e.g. the menu was edited in Shopify since).
     *
     * @param  list<array{handle: string, title: string, gid: string|null}>  $menu
     * @param  list<string>  $chosen  collection ids, in the client's order
     * @return list<array{handle: string, title: string, gid: string|null}>
     */
    private function inChosenOrder(array $menu, array $chosen): array
    {
        $byGid = collect($menu)->filter(fn (array $category): bool => $category['gid'] !== null)->keyBy('gid');
        $ordered = collect($chosen)->map(fn (string $gid): ?array => $byGid->get($gid))->filter()->unique('handle')->values()->all();

        return $ordered !== [] ? $ordered : array_values(collect($menu)->unique('handle')->all());
    }

    /**
     * @param  list<HomeTab>  $saved
     * @param  list<string>  $chosen
     * @return list<array{handle: string, title: string, gid: string|null}>
     */
    private function fromSavedTabs(array $saved, array $chosen): array
    {
        $tabs = collect($saved)->map(fn (HomeTab $tab): array => [
            'handle' => (string) $tab->category_handle,
            'title' => self::title($tab->category_title, null),
            'gid' => $tab->category_gid,
        ]);

        if ($chosen === []) {
            return $tabs->sortBy('title')->values()->all();
        }

        $byGid = $tabs->filter(fn (array $tab): bool => $tab['gid'] !== null)->keyBy('gid');

        return collect($chosen)->map(fn (string $gid): ?array => $byGid->get($gid))->filter()->values()->all();
    }

    /** The name shoppers see; never the collection handle. */
    private static function title(?string $title, ?string $saved): string
    {
        $title = trim((string) $title);

        return $title !== '' ? $title : (trim((string) $saved) !== '' ? trim((string) $saved) : 'Untitled category');
    }
}
