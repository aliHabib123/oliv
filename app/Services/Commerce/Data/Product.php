<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A catalog product.
 *
 * Ids (`id`, variant ids, `collectionIds`) are opaque strings owned by the provider:
 * pass them back to the same provider unchanged and never parse them elsewhere.
 * `slug` is the store's URL key for the product and `url` its web page. `brandId`
 * is what ProductQuery::$brands and Brand::$id expect; `brand` is the display name.
 * `attributes` uses neutral names where one exists: `origin` ("Oman") and
 * `pack_size` ("1 kg") are display strings every adapter should fill when it can.
 */
final readonly class Product implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<string>  $tags
     * @param  list<Image>  $images
     * @param  list<ProductOption>  $options
     * @param  list<Variant>  $variants
     * @param  list<string>  $collectionIds
     * @param  array<string, string>  $attributes  extra store fields (origin, pack_size, material, ...)
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $slug = null,
        public string $description = '',
        public ?string $descriptionHtml = null,
        public ?string $brand = null,
        public ?string $productType = null,
        public array $tags = [],
        public bool $available = true,
        public ?Money $minPrice = null,
        public ?Money $maxPrice = null,
        public ?Money $compareAtPrice = null,
        public ?Image $featuredImage = null,
        public array $images = [],
        public array $options = [],
        public array $variants = [],
        public array $collectionIds = [],
        public array $attributes = [],
        public ?string $brandId = null,
        public ?string $url = null,
    ) {}

    private function mapProperties(): array
    {
        return ['attributes'];
    }
}
