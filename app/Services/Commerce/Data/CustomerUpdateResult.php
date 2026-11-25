<?php

namespace App\Services\Commerce\Data;

/**
 * `access` is set when the update changed the password: the platform then
 * invalidated every earlier session and this is the new one.
 */
final readonly class CustomerUpdateResult
{
    public function __construct(
        public Customer $customer,
        public ?CustomerAccess $access = null,
    ) {}
}
