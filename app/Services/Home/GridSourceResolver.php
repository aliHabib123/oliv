<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Image;
use App\Services\Commerce\IdCodec;
use App\Support\LocalizedText;

/**
 * Turns the automatic sources of shop_by_category / shop_by_brand grids (sections v1.2
 * `props.source`: menu, brands, mixed) into concrete items {link, title, image?}, so the
 * app keeps receiving plain items and `source` never leaves the server.
 *
 * Store reads go through CommerceManager::forTenant(), so they are cached per client
 * exactly like /v1/catalog. Titles are read in each of the client's languages (same country);
 * a language the store doesn't translate is left out of the title. Without a store image the item
 * has no `image` and the app draws a text tile. A store error leaves only the client's
 * own items; a grid with no items at all is left out. After a store error the store isn't
 * called again for a minute (HomeStoreHealth), and reads use a short timeout.
 */
class GridSourceResolver
{
    public const GRID_TYPES = ['shop_by_category', 'shop_by_brand'];

    public const AUTO_SOURCES = ['menu', 'brands', 'mixed'];

    public const MAX_ITEMS = 24;

    public function __construct(
        private CommerceManager $commerce,
        private IdCodec $ids,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    public function resolve(array $sections, Tenant $tenant, ?CommerceContext $context = null): array
    {
        $stores = new ResolverStores($this->commerce, $tenant, $context);
        $resolved = [];

        foreach ($sections as $section) {
            if (! in_array($section['type'] ?? null, self::GRID_TYPES, true)) {
                $resolved[] = $section;

                continue;
            }

            $items = $this->resolveItems($section, $tenant, $stores);

            if ($items === []) {
                continue;
            }

            $props = $section['props'];
            unset($props['source']);
            $props['items'] = $items;
            $section['props'] = $props;
            $resolved[] = $section;
        }

        return $resolved;
    }

    /**
     * The items one grid shows right now (for the editor's live count and the legacy copy).
     *
     * @param  array<string, mixed>  $section
     * @return list<array<string, mixed>>
     */
    public function items(array $section, Tenant $tenant, ?CommerceContext $context = null): array
    {
        return $this->resolveItems($section, $tenant, new ResolverStores($this->commerce, $tenant, $context));
    }

    /**
     * @param  array<string, mixed>  $section
     * @return list<array<string, mixed>>
     */
    private function resolveItems(array $section, Tenant $tenant, ResolverStores $stores): array
    {
        $props = is_array($section['props'] ?? null) ? $section['props'] : [];
        $own = array_values(array_filter(is_array($props['items'] ?? null) ? $props['items'] : [], 'is_array'));
        $source = is_array($props['source'] ?? null) ? $props['source'] : ['type' => 'manual'];
        $type = $source['type'] ?? 'manual';

        if (! in_array($type, self::AUTO_SOURCES, true)) {
            return $own;
        }

        $limit = min(self::MAX_ITEMS, max(1, (int) ($source['limit'] ?? self::MAX_ITEMS)));

        try {
            $auto = $section['type'] === 'shop_by_brand'
                ? $this->brandItems($stores, $tenant)
                : $this->categoryItems($stores, $tenant, is_string($source['parent'] ?? null) ? $source['parent'] : null);
        } catch (\Throwable) {
            // Logged once per window by HomeStoreHealth; only the client's own items remain.
            $auto = [];
        }

        if ($type !== 'mixed') {
            return array_slice($auto, 0, $limit);
        }

        // The client's own items always stay; the store fills the rest up to the limit.
        $taken = array_flip(array_map(fn (array $item) => ($item['link']['type'] ?? '').':'.($item['link']['value'] ?? ''), $own));
        $items = $own;

        foreach ($auto as $item) {
            if (count($items) >= max($limit, count($own))) {
                break;
            }

            if (! isset($taken[$item['link']['type'].':'.$item['link']['value']])) {
                $items[] = $item;
            }
        }

        return array_slice($items, 0, self::MAX_ITEMS);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function categoryItems(ResolverStores $stores, Tenant $tenant, ?string $parent): array
    {
        $categories = $stores->categories();
        $nodes = $parent === null ? $categories : ($this->find($categories, $this->ids->decode($tenant->commercePlatform(), $parent))?->children ?? []);
        // A language without a menu: titles stay without it.
        $translations = [];

        foreach ($stores->otherLanguages as $language) {
            $translations[$language] = $this->titles($stores->translatedCategories($language) ?? []);
        }

        $items = [];

        foreach ($nodes as $category) {
            if ($category->collectionId === null || trim($category->title) === '') {
                continue;
            }

            $items[] = $this->item(
                ['type' => 'category', 'value' => $this->ids->encode($tenant->commercePlatform(), $category->collectionId)],
                [$stores->defaultLanguage => $category->title, ...array_map(fn (array $titles) => $titles[$category->id] ?? null, $translations)],
                $category->image,
                'tile',
            );
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function brandItems(ResolverStores $stores, Tenant $tenant): array
    {
        return array_values(array_map(
            fn (Brand $brand) => $this->item(
                ['type' => 'brand', 'value' => $this->ids->encode($tenant->commercePlatform(), $brand->id)],
                [$stores->defaultLanguage => $brand->name],
                $brand->logo,
                'logo',
            ),
            array_filter($stores->brands(self::MAX_ITEMS), fn (Brand $brand) => trim($brand->name) !== ''),
        ));
    }

    /**
     * A translation equal to the default language's title is no translation, so it is left out.
     *
     * @param  array{type: string, value: string}  $link
     * @param  array<string, ?string>  $titles  default language first
     * @return array<string, mixed>
     */
    private function item(array $link, array $titles, ?Image $image, string $ratio): array
    {
        $title = LocalizedText::clean($titles) ?? [];
        $default = reset($title);

        $item = [
            'link' => $link,
            'title' => array_filter($title, fn (string $text, string $language) => $language === array_key_first($title) || $text !== $default, ARRAY_FILTER_USE_BOTH),
        ];

        if ($image !== null && preg_match('#^https?://#i', $image->url)) {
            $item['image'] = ['url' => $image->url, 'ratio' => $ratio];
        }

        return $item;
    }

    /**
     * @param  list<Category>  $categories
     */
    private function find(array $categories, string $collectionId): ?Category
    {
        foreach ($categories as $category) {
            if ($category->collectionId === $collectionId) {
                return $category;
            }

            if ($found = $this->find($category->children, $collectionId)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  list<Category>  $categories
     * @return array<string, string> category id => title
     */
    private function titles(array $categories): array
    {
        $titles = [];

        foreach ($categories as $category) {
            $titles[$category->id] = $category->title;
            $titles += $this->titles($category->children);
        }

        return $titles;
    }
}
