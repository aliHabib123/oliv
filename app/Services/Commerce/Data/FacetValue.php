<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A selectable facet value. To apply it, pass `token` back in
 * ProductQuery::$facetTokens; tokens are opaque and provider-specific.
 */
final readonly class FacetValue implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public string $label,
        public string $token,
        public int $count = 0,
    ) {}
}
