<?php

namespace App\Services\Home;

use App\Models\Tenant;
use App\Services\Branding\BrandingPreview;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Brand;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\IdCodec;

/**
 * Searches a client's store for the Home screen editor's link picker and rail sources.
 *
 * Goes through CommerceManager::forTenant(), so results are cached exactly like the
 * /v1/catalog endpoints (CachingCommerceProvider). Ids are opaque: they are passed
 * through IdCodec like the API does and never parsed. Store errors give no results
 * rather than breaking the editor.
 */
class CatalogLookup
{
    public const KINDS = ['product', 'collection', 'category', 'brand'];

    private const LIMIT = 20;

    private ?CommerceProvider $provider = null;

    public function __construct(
        private Tenant $tenant,
        private CommerceManager $commerce,
        private IdCodec $ids,
    ) {}

    public static function for(Tenant $tenant): self
    {
        return new self($tenant, app(CommerceManager::class), app(IdCodec::class));
    }

    /**
     * @return array<string, string> public id => label
     */
    public function search(string $kind, ?string $term): array
    {
        $term = trim((string) $term);

        return $this->guard(function () use ($kind, $term): array {
            $options = match ($kind) {
                'product' => $term === '' ? [] : $this->productOptions($this->provider()->search($term, new ProductQuery(first: self::LIMIT))->items),
                'collection' => $this->filter($this->collectionOptions(), $term),
                'category' => $this->filter($this->categoryOptions(), $term),
                'brand' => $this->brandOptions($this->provider()->brands($term === '' ? null : $term, self::LIMIT)),
                default => [],
            };

            return array_slice($options, 0, self::LIMIT, true);
        }, []);
    }

    /**
     * Label for a stored id; null when the store no longer has it.
     */
    public function label(string $kind, ?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $this->guard(function () use ($kind, $id): ?string {
            $native = $this->ids->decode($this->platform(), $id);

            return match ($kind) {
                'product' => ($product = $this->provider()->product($native)) ? $this->productLabel($product) : null,
                'collection' => $this->provider()->collection($native)?->title,
                'category' => $this->categoryOptions()[$id] ?? $this->provider()->collection($native)?->title,
                'brand' => collect($this->provider()->brands(null, PHP_INT_MAX))->first(fn (Brand $brand) => $brand->id === $native)?->name,
                default => null,
            };
        }, null);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> public id => label, in the given order; unknown ids keep the id as label
     */
    public function productLabels(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $found = $this->guard(fn (): array => $this->productOptions($this->provider()->productsByIds(
            array_map(fn (string $id) => $this->ids->decode($this->platform(), $id), $ids),
        )), []);

        $labels = [];

        foreach ($ids as $id) {
            $labels[$id] = $found[$id] ?? $id;
        }

        return $labels;
    }

    /**
     * Products a product row shows, for the editor's phone preview: the row's source
     * (contracts product_source) read from the store like the app would, in the given
     * language. Null when the store can't be read, so the preview can draw placeholders.
     * Card 8.6 adds the prices in minor units (amount, compare_amount, currency), the first option
     * (option name and up to 5 values; none for Shopify's default "Title") and the plain description.
     *
     * @param  array<string, mixed>  $source
     * @return list<array{title: string, brand: ?string, price: ?string, compare_at: ?string, image: ?string, amount: ?int, compare_amount: ?int, currency: ?string, option: ?string, values: list<string>, description: string}>|null
     */
    public function railProducts(array $source, int $limit, ?string $language = null): ?array
    {
        $limit = max(1, min($limit, 12));

        return $this->guard(function () use ($source, $limit, $language): array {
            $provider = $this->provider();

            if ($language !== null && in_array($language, CommerceContext::languages(), true)) {
                $provider = $provider->withContext(new CommerceContext($language));
            }

            $value = is_string($source['value'] ?? null) && $source['value'] !== '' ? $this->decode($source['value']) : null;

            $products = match ($source['type'] ?? 'newest') {
                'manual' => $provider->productsByIds(array_map(
                    fn (string $id) => $this->decode($id),
                    array_slice(array_values(array_filter((array) ($source['product_ids'] ?? []), 'is_string')), 0, $limit),
                )),
                'collection', 'category' => $value === null ? [] : $provider->products(new ProductQuery(collectionId: $value, first: $limit))->items,
                'brand' => $value === null ? [] : $provider->products(new ProductQuery(brands: [$value], first: $limit))->items,
                default => $provider->products(new ProductQuery(sort: ProductSort::Newest, first: $limit))->items,
            };

            return array_values(array_map(self::productCard(...), array_slice($products, 0, $limit)));
        }, null);
    }

    /**
     * A product as the previews draw a card (product rows, the Branding phone, the landing page grid).
     *
     * @return array{title: string, brand: ?string, price: ?string, compare_at: ?string, image: ?string, amount: ?int, compare_amount: ?int, currency: ?string, option: ?string, values: list<string>, description: string, unit: ?string, off: ?int}
     */
    public static function productCard(Product $product): array
    {
        $card = [
            'title' => $product->title,
            'brand' => $product->brand,
            'price' => self::money($product->minPrice),
            'compare_at' => $product->compareAtPrice && $product->minPrice && $product->compareAtPrice->amount > $product->minPrice->amount
                ? self::money($product->compareAtPrice)
                : null,
            'image' => $product->featuredImage?->url ?? ($product->images[0]->url ?? null),
            // Card 8.6: prices in minor units, so the Branding preview can add up the bag and show the discount.
            'amount' => $product->minPrice?->amount,
            'compare_amount' => $product->compareAtPrice && $product->minPrice && $product->compareAtPrice->amount > $product->minPrice->amount
                ? $product->compareAtPrice->amount
                : null,
            // Card 8.6: the product page's "Available Options" line (Shopify's default "Title" option is no choice).
            'option' => ($option = $product->options[0] ?? null) && $option->name !== 'Title' ? $option->name : null,
            'values' => $option && $option->name !== 'Title' ? array_values(array_slice($option->values, 0, 5)) : [],
            // Card 8.6: the product page's description (plain text, the app shows 3 lines).
            'description' => mb_substr(trim($product->description), 0, 600),
            'currency' => $product->minPrice?->currency,
            // Card 8.16: Grocery's card line under the name ("Oman • 1 kg").
            'unit' => self::unitLine($product),
        ];
        // Card 8.16: the cards' discount pill ("24% off" / "24% Off").
        $card['off'] = BrandingPreview::percentOff($card);

        return $card;
    }

    /** Store fields read as the origin and the pack size, as the app reads them (product_pack_info.dart). */
    private const ORIGIN_KEYS = ['origin', 'country_of_origin', 'origin_country'];

    private const PACK_SIZE_KEYS = ['pack_size', 'net_weight', 'unit_size'];

    private const SIZE_OPTIONS = ['size', 'pack size', 'weight', 'net weight', 'volume', 'pack', 'unit'];

    /**
     * Grocery's card line: "origin • pack size", either alone, or null. The pack size is the first variant's,
     * else the product's pack size field, else its size option, else its title unless it is the platform's
     * "Default Title" (the app's ProductPackInfo.fromCommerce).
     */
    public static function unitLine(Product $product): ?string
    {
        $field = function (array $values, array $keys): ?string {
            foreach ($keys as $key) {
                foreach ($values as $name => $value) {
                    if (is_string($value) && strtolower(trim((string) $name)) === $key && trim($value) !== '') {
                        return trim($value);
                    }
                }
            }

            return null;
        };

        $variant = $product->variants[0] ?? null;
        $title = trim((string) $variant?->title);
        $pack = trim((string) $variant?->packSize) ?: null;
        $pack ??= $field($product->attributes, self::PACK_SIZE_KEYS)
            ?? $field($variant?->options ?? [], self::SIZE_OPTIONS)
            ?? ($title === '' || in_array(strtolower($title), ['default title', 'default'], true) ? null : $title);

        $parts = array_filter([$field($product->attributes, self::ORIGIN_KEYS), $pack]);

        return $parts === [] ? null : implode(' • ', $parts);
    }

    /**
     * Card 8.6: the store's top-level categories, all of them (the app's category tabs on Home split one
     * row between them), in the given language. Null when the store can't be read.
     *
     * @return list<string>|null
     */
    public function topCategories(?string $language = null): ?array
    {
        return $this->guard(function () use ($language): array {
            $provider = $this->provider();

            if ($language !== null && in_array($language, CommerceContext::languages(), true)) {
                $provider = $provider->withContext(new CommerceContext($language));
            }

            return array_values(array_map(fn (Category $category): string => $category->title, $provider->categories()));
        }, null);
    }

    /** Card 8.6: the store's currency (ISO code), or null when the store can't be read. */
    public function currency(): ?string
    {
        return $this->guard(fn (): ?string => $this->provider()->storeSettings()->currency ?: null, null);
    }

    private static function money(?Money $money): ?string
    {
        return $money ? "{$money->currency} {$money->toDecimal()}" : null;
    }

    /**
     * Categories that have child categories, for "show the children of" choices.
     *
     * @return array<string, string> public collection id => label
     */
    public function parentCategories(): array
    {
        return $this->guard(function (): array {
            $options = [];

            foreach ($this->flatCategories($this->provider()->categories()) as [$category, $label]) {
                if ($category->collectionId !== null && $category->children !== []) {
                    $options[$this->encode($category->collectionId)] ??= $label;
                }
            }

            return $options;
        }, []);
    }

    public function decode(string $id): string
    {
        return $this->ids->decode($this->platform(), $id);
    }

    /**
     * @param  list<Product>  $products
     * @return array<string, string>
     */
    private function productOptions(array $products): array
    {
        $options = [];

        foreach ($products as $product) {
            $options[$this->encode($product->id)] = $this->productLabel($product);
        }

        return $options;
    }

    private function productLabel(Product $product): string
    {
        return $product->brand ? "{$product->title} · {$product->brand}" : $product->title;
    }

    /**
     * @return array<string, string>
     */
    private function collectionOptions(): array
    {
        $options = [];
        $after = null;

        // Stores rarely have more than a few hundred collections; stop at 1,000.
        for ($page = 0; $page < 4; $page++) {
            $result = $this->provider()->collections(250, $after);

            foreach ($result->items as $collection) {
                /** @var Collection $collection */
                $options[$this->encode($collection->id)] = $collection->title;
            }

            if (! $result->hasNextPage || $result->endCursor === null) {
                break;
            }

            $after = $result->endCursor;
        }

        asort($options, SORT_NATURAL | SORT_FLAG_CASE);

        return $options;
    }

    /**
     * Categories in the store's menu that open a collection, labelled with their path
     * ("Women › Dresses") and keyed by that collection id: a category link's value is the
     * category's collection id (contracts/sections/v1/common.schema.json#/$defs/link).
     * Menu items that link to a URL, page or product can't be picked.
     *
     * @return array<string, string>
     */
    private function categoryOptions(): array
    {
        $options = [];

        foreach ($this->flatCategories($this->provider()->categories()) as [$category, $label]) {
            if ($category->collectionId !== null) {
                $options[$this->encode($category->collectionId)] ??= $label;
            }
        }

        return $options;
    }

    /**
     * @param  list<Category>  $categories
     * @return list<array{0: Category, 1: string}>
     */
    private function flatCategories(array $categories, string $prefix = ''): array
    {
        $flat = [];

        foreach ($categories as $category) {
            $label = $prefix === '' ? $category->title : "{$prefix} › {$category->title}";
            $flat[] = [$category, $label];
            array_push($flat, ...$this->flatCategories($category->children, $label));
        }

        return $flat;
    }

    /**
     * @param  list<Brand>  $brands
     * @return array<string, string>
     */
    private function brandOptions(array $brands): array
    {
        $options = [];

        foreach ($brands as $brand) {
            $options[$this->encode($brand->id)] = $brand->name;
        }

        return $options;
    }

    /**
     * @param  array<string, string>  $options
     * @return array<string, string>
     */
    private function filter(array $options, string $term): array
    {
        if ($term === '') {
            return $options;
        }

        $term = mb_strtolower($term);

        return array_filter($options, fn (string $label) => str_contains(mb_strtolower($label), $term));
    }

    private function encode(string $id): string
    {
        return $this->ids->encode($this->platform(), $id);
    }

    private function platform(): string
    {
        return $this->tenant->commercePlatform();
    }

    private function provider(): CommerceProvider
    {
        return $this->provider ??= $this->commerce->forTenant($this->tenant);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function guard(callable $callback, mixed $fallback): mixed
    {
        // Shares the store-down flag with /v1/home and the preview: no calls while it is up.
        if (HomeStoreHealth::isDown($this->tenant->id)) {
            return $fallback;
        }

        try {
            // Editor reads use the short home timeout, so a slow store can't freeze the page.
            return HomeStoreHealth::read($callback);
        } catch (\Throwable $exception) {
            HomeStoreHealth::failed($this->tenant->id, $exception, ['while' => 'looking up the store in the editor']);

            return $fallback;
        }
    }
}
