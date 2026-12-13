<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A product option such as Size or Color and the values it offers.
 */
final readonly class ProductOption implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<string>  $values
     */
    public function __construct(
        public string $name,
        public array $values = [],
    ) {}
}
