<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A node of the store's category tree (its navigation menu). List the products of
 * a `collection` category by passing `collectionId` to CommerceProvider::products().
 * Other types are links: `url` is the web address and `slug` the target's handle
 * when there is one (a product's slug works with productBySlug()).
 */
final readonly class Category implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<Category>  $children
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $collectionId = null,
        public ?string $slug = null,
        public ?Image $image = null,
        public array $children = [],
        public CategoryType $type = CategoryType::Collection,
        public ?string $url = null,
    ) {}
}
