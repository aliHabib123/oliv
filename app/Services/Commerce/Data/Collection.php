<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A group of products in the store. `id` is opaque (see Product).
 */
final readonly class Collection implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public string $title,
        public ?string $slug = null,
        public string $description = '',
        public ?Image $image = null,
    ) {}
}
