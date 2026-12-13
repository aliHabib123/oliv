<?php

namespace App\Services\Commerce\Data;

/**
 * Filters, sort and paging for CommerceProvider::products() and ::search().
 * Values inside one filter are OR-ed; different filters are AND-ed.
 */
final readonly class ProductQuery
{
    /**
     * @param  list<string>  $brands  Brand ids
     * @param  list<string>  $productTypes
     * @param  list<string>  $tags
     * @param  array<string, list<string>>  $options  option name => accepted values, e.g. ['Size' => ['S', 'M']]
     * @param  list<string>  $facetTokens  FacetValue tokens from a previous ProductPage
     * @param  list<string>  $collectionIds  products() only: products in any of these collections; ignored with a
     *                                       collectionId or collectionSlug. Stores that can't list several collections
     *                                       at once may answer short pages (keep paging while hasNextPage)
     */
    public function __construct(
        public ?string $collectionId = null,
        public ?string $collectionSlug = null,
        public array $brands = [],
        public array $productTypes = [],
        public array $tags = [],
        public array $options = [],
        public ?bool $available = null,
        public ?Money $minPrice = null,
        public ?Money $maxPrice = null,
        public array $facetTokens = [],
        public ProductSort $sort = ProductSort::Default,
        public int $first = 20,
        public ?string $after = null,
        public array $collectionIds = [],
    ) {}

    public function inCollection(): bool
    {
        return $this->collectionId !== null || $this->collectionSlug !== null;
    }

    /**
     * A copy listing one collection only.
     */
    public function withCollection(string $collectionId): self
    {
        return new self(
            collectionId: $collectionId,
            brands: $this->brands,
            productTypes: $this->productTypes,
            tags: $this->tags,
            options: $this->options,
            available: $this->available,
            minPrice: $this->minPrice,
            maxPrice: $this->maxPrice,
            facetTokens: $this->facetTokens,
            sort: $this->sort,
            first: $this->first,
            after: $this->after,
        );
    }
}
