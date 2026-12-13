<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A brand. `id` is opaque and is what ProductQuery::$brands expects.
 */
final readonly class Brand implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public string $name,
        public ?Image $logo = null,
    ) {}
}
