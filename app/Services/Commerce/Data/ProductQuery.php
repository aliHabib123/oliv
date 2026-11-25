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
    ) {}

    public function inCollection(): bool
    {
        return $this->collectionId !== null || $this->collectionSlug !== null;
    }
}
