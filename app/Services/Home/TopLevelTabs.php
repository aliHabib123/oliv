<?php

namespace App\Services\Home;

use App\Models\HomeTab;
use App\Models\Tenant;
use App\Services\Categories\StoreCategories;
use App\Services\CategorySyncService;
use Illuminate\Support\Facades\Cache;

/**
 * Card 8.8: the Home screen tabs a client has with "A Home screen for each top-level category": one per
 * top-level category, in the client's order (the categories they chose on Top-level categories, card 8.7),
 * named as shoppers see the category, never by its collection handle.
 *
 * The store's category menu is what the app shows; the client's saved choice (StoreCategories::selection())
 * orders it and leaves out anything they didn't choose. When the store can't be read, the last list read
 * from it stands in, else the client's saved tabs for their chosen categories. The Setup step counts the
 * same list without calling the store (known()), so the editor and Setup agree (card 8.8 QA). Tabs of categories that are no longer top-level
 * aren't listed; their content is kept (staff see it on the Client page).
 */
class TopLevelTabs
{
    public function __construct(
        private CategorySyncService $categories,
        private StoreCategories $storeCategories,
    ) {}

    /**
     * store_read is false when the store couldn't be read (any failure): the list then comes from the last
     * list read, else from saved tabs.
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
                // Any failed read is "not read" (an outage also marks the store down for a while): a failure
                // must never look like a store without categories (card 8.8 QA).
                HomeStoreHealth::failed($tenant->id, $exception, ['while' => 'loading home screen tabs']);
                $menu = null;
            }
        }

        $saved = HomeTab::where('tenant_id', $tenant->id)->whereNotNull('category_handle')
            ->get(['category_handle', 'category_title', 'category_gid']);

        if ($menu === null) {
            // The last list read from the store, else the client's saved tabs of their chosen categories.
            $last = Cache::get(self::cacheKey($tenant->id));

            return ['categories' => is_array($last) ? $last : $this->fromSavedTabs($saved->all(), $chosen), 'store_read' => false];
        }

        $titles = $saved->pluck('category_title', 'category_handle');
        $menu = array_map(fn (array $category): array => [
            'handle' => $category['handle'],
            'title' => self::title($category['title'] ?? null, $titles[$category['handle']] ?? null),
            'gid' => $category['gid'] ?? null,
        ], $menu);

        $categories = $this->inChosenOrder($menu, $chosen);

        // Only a real list stands in later; an empty answer is never kept as the last list.
        if ($categories !== []) {
            Cache::put(self::cacheKey($tenant->id), $categories, self::LAST_READ_TTL);
        } else {
            self::forget($tenant->id);
        }

        return ['categories' => $categories, 'store_read' => true];
    }

    /**
     * The top-level categories without calling the store, for checks that run on every save (the Setup
     * step): the last list read from the store (the editor reads it), else the client's chosen categories
     * with the details of their saved tabs.
     *
     * @return list<array{handle: string, title: string, gid: string|null}>
     */
    public function known(Tenant $tenant): array
    {
        $last = Cache::get(self::cacheKey($tenant->id));

        if (is_array($last)) {
            return $last;
        }

        $saved = HomeTab::where('tenant_id', $tenant->id)->whereNotNull('category_gid')->get()->keyBy('category_gid');

        return array_values(array_map(fn (string $gid): array => [
            'handle' => (string) ($saved->get($gid)?->category_handle ?? $gid),
            'title' => self::title($saved->get($gid)?->category_title, null),
            'gid' => $gid,
        ], array_values(array_unique(array_filter($this->storeCategories->selection($tenant), 'is_string')))));
    }

    /** How long the last list read from the store stands in while the store can't be read. */
    public const LAST_READ_TTL = 7 * 24 * 3600;

    /**
     * Drops the last list read from the store, when the client's categories change (StoreCategories::remember(),
     * used by Store details, the sign-up step and the sync from the store), so Setup counts the new ones at once.
     */
    public static function forget(int $tenantId): void
    {
        Cache::forget(self::cacheKey($tenantId));
    }

    private static function cacheKey(int $tenantId): string
    {
        return "top-level-tabs:{$tenantId}";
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
