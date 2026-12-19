<?php

namespace App\Services\Categories;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Home\TopLevelTabs;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The client's categories: which of the store's collections the app shows, in what order (card 6.16).
 * One place for the sign-up step and Settings > Store details, so they cannot drift apart.
 *
 * The saved selection (categories.collection_ids) and the store's category menu stay in step:
 * save() writes the menu through the connection and only then the selection; the sync from the
 * store (CategorySyncService) writes the selection from the menu with remember().
 */
class StoreCategories
{
    /** Shown when the store refuses the connection (token expired or revoked). */
    public const RECONNECT_MESSAGE = 'Your Shopify store isn\'t connected. Connect it above, then come back to pick your top-level categories.';

    /** Seconds a save waits for another save of the same client to finish. */
    public int $lockWait = 10;

    public function __construct(private CommerceManager $commerce) {}

    /**
     * The store's collections the client can pick from.
     *
     * @return list<array{id: string, title: string, handle: ?string, image_url: ?string}>
     *
     * @throws StoreCategoriesException
     */
    public function collections(Tenant $tenant): array
    {
        try {
            return array_map(fn (Collection $collection): array => [
                'id' => $collection->id,
                'title' => $collection->title,
                'handle' => $collection->slug,
                'image_url' => $collection->image?->url,
            ], $this->commerce->forTenant($tenant)->allCollections());
        } catch (UnauthorizedException $e) {
            throw new StoreCategoriesException(self::RECONNECT_MESSAGE, previous: $e);
        } catch (\Throwable $e) {
            Log::error('Categories: failed to load collections', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

            throw new StoreCategoriesException("We couldn't load your collections. Please try again.", previous: $e);
        }
    }

    /**
     * Make these collections (ids, in order) the store's categories: the menu is written first, the saved
     * selection only after it succeeded, so a failed write leaves the old selection as it was.
     *
     * @param  array<int, string>  $collectionIds
     *
     * @throws StoreCategoriesException
     */
    public function save(Tenant $tenant, array $collectionIds): void
    {
        // One save at a time per client, so two saves can't interleave their menu write and selection.
        try {
            Cache::lock("store-categories:{$tenant->id}", 120)->block($this->lockWait, fn () => $this->write($tenant, $collectionIds));
        } catch (LockTimeoutException $e) {
            throw new StoreCategoriesException('Your categories are being saved right now. Wait a moment and try again.', previous: $e);
        }
    }

    /**
     * @param  array<int, string>  $collectionIds
     */
    private function write(Tenant $tenant, array $collectionIds): void
    {
        try {
            // Re-fetch from the store so titles and ids are trusted, in the order picked.
            $store = $this->commerce->forTenant($tenant);
            $all = collect($store->allCollections())->keyBy('id');
            $chosen = collect($collectionIds)
                ->map(fn (string $id): ?Collection => $all->get($id))
                ->filter()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            throw $this->failed($tenant, $e);
        }

        if (empty($chosen)) {
            throw new StoreCategoriesException("We couldn't find those collections in your store. Reload the page and try again.");
        }

        try {
            $store->replaceCategories($chosen);
        } catch (\Throwable $e) {
            throw $this->failed($tenant, $e);
        }

        try {
            $this->remember($tenant, array_map(fn (Collection $collection): string => $collection->id, $chosen));
        } catch (\Throwable $e) {
            Log::error('Categories: the menu was written but the selection could not be saved', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

            throw new StoreCategoriesException('Your categories were updated in Shopify but we couldn\'t save them here. Press "Update categories from Shopify" to fix it.', previous: $e);
        }
    }

    /**
     * Store the selection (the ids in menu order) without touching the store.
     *
     * @param  array<int, string>  $collectionIds
     */
    public function remember(Tenant $tenant, array $collectionIds): void
    {
        $config = AppConfiguration::firstOrCreate(['tenant_id' => $tenant->id], ['config' => []]);
        $full = $config->config ?? [];
        $full['categories'] = ['collection_ids' => array_values($collectionIds)];
        // Surfacing category tabs depends on this sync flag elsewhere in the app.
        $full['basic'] = array_merge($full['basic'] ?? [], ['sync_level_0_categories' => true]);
        $config->config = $full;
        $config->save();

        // Card 8.8 QA: the Home editor's and Setup's last list of top-level categories is out of date now.
        DB::afterCommit(fn () => TopLevelTabs::forget($tenant->id));
    }

    /**
     * @return array<int, string>
     */
    public function selection(Tenant $tenant): array
    {
        return AppConfiguration::where('tenant_id', $tenant->id)->first()?->config['categories']['collection_ids'] ?? [];
    }

    private function failed(Tenant $tenant, \Throwable $e): StoreCategoriesException
    {
        if ($e instanceof UnauthorizedException) {
            return new StoreCategoriesException(self::RECONNECT_MESSAGE, previous: $e);
        }

        Log::error('Categories: failed to build the category menu', ['tenant_id' => $tenant->id, 'error' => $e->getMessage()]);

        return new StoreCategoriesException("We couldn't save your categories. Please try again.", previous: $e);
    }
}
