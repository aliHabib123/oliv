<?php

namespace App\Services\Commerce\Data;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Card 8.12: how the store signs shoppers in.
 *
 * `hosted`: the store has its own sign-in page the app can open (OAuth with PKCE), showing the
 * sign-in options the merchant turned on; false when shoppers sign in with email and password.
 * `methods`: those options ("google", "apple", "facebook", "shop", "email"), or null when the
 * platform doesn't say. `appCallbackScheme`: the URL scheme the app must use to come back from
 * the store's sign-in page, when the platform dictates one.
 */
final readonly class StoreSignIn implements Arrayable
{
    use SerializesData;

    /**
     * @param  list<string>|null  $methods
     */
    public function __construct(
        public bool $hosted,
        public ?array $methods = null,
        public ?string $appCallbackScheme = null,
    ) {}
}
