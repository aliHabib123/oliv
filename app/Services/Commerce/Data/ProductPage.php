<?php

namespace App\Services\Commerce\Data;

/**
 * @extends Page<Product>
 */
final readonly class ProductPage extends Page
{
    /**
     * @param  list<Product>  $items
     * @param  list<Facet>  $facets
     */
    public function __construct(
        array $items,
        bool $hasNextPage = false,
        ?string $endCursor = null,
        public array $facets = [],
        public ?int $totalCount = null,
    ) {
        parent::__construct($items, $hasNextPage, $endCursor);
    }
}
