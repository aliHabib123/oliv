<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A checkout hosted by the store: the shopper finishes paying on `url`.
 */
final readonly class WebCheckout implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public string $url,
        public ?Money $subtotal = null,
        public ?Money $total = null,
    ) {}
}
