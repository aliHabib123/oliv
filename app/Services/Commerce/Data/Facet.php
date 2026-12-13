<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A filter the shopper can apply to a product list (Brand, Size, Price, ...).
 */
final readonly class Facet implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<FacetValue>  $values
     */
    public function __construct(
        public string $id,
        public string $label,
        public FacetType $type = FacetType::List,
        public array $values = [],
    ) {}
}
