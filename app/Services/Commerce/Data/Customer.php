<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * A signed-in shopper's account. `id` is opaque; `phone` is E.164 or null.
 */
final readonly class Customer implements Arrayable
{
    use SerializesData;

    public function __construct(
        public string $id,
        public string $email,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public ?string $phone = null,
        public bool $acceptsMarketing = false,
        public ?CustomerAddress $defaultAddress = null,
    ) {}
}
