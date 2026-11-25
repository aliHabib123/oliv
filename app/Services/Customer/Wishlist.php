<?php

namespace App\Services\Customer;

use App\Models\Tenant;
use App\Models\WishlistItem;
use Illuminate\Support\Facades\DB;

/**
 * Shoppers' saved product ids, per client and customer, newest first. Ids are stored as
 * sent and never checked against the store.
 */
class Wishlist
{
    public const MAX_ITEMS = 500;

    /**
     * @return list<string>
     */
    public function productIds(Tenant $tenant, string $customerId): array
    {
        return WishlistItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->orderByDesc('id')
            ->pluck('product_id')
            ->all();
    }

    /**
     * Ids already saved keep their place; new ones go first, in the order sent. False
     * (and nothing saved) when the list would pass MAX_ITEMS.
     *
     * @param  list<string>  $productIds
     */
    public function add(Tenant $tenant, string $customerId, array $productIds): bool
    {
        return DB::transaction(function () use ($tenant, $customerId, $productIds) {
            $saved = $this->productIds($tenant, $customerId);
            $new = array_values(array_diff(array_unique($productIds), $saved));

            if (count($saved) + count($new) > self::MAX_ITEMS) {
                return false;
            }

            $now = now();

            WishlistItem::insertOrIgnore(array_map(fn (string $productId) => [
                'tenant_id' => $tenant->id,
                'customer_id' => $customerId,
                'product_id' => $productId,
                'created_at' => $now,
            ], array_reverse($new)));

            return true;
        });
    }

    /**
     * @param  list<string>  $productIds
     */
    public function remove(Tenant $tenant, string $customerId, array $productIds): void
    {
        WishlistItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->whereIn('product_id', $productIds)
            ->delete();
    }

    public function clear(Tenant $tenant, string $customerId): void
    {
        WishlistItem::query()
            ->where('tenant_id', $tenant->id)
            ->where('customer_id', $customerId)
            ->delete();
    }
}
