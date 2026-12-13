<?php

namespace App\Services\Shopify;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Starts the Shopify OAuth connect (card 6.3): one place for onboarding step 1 and the portal's
 * "Reconnect Shopify". The attempt is bound to one client and shop in the browser's session;
 * ShopifyOnboardingController::callback() checks it. A portal attempt also records who started it
 * and the portal page to return to (built here on the server, never taken from the request).
 */
class ShopifyConnectFlow
{
    public const SESSION_KEY = 'shopify_oauth';

    public const INVALID_DOMAIN = 'Enter a valid Shopify store URL, e.g. your-store.myshopify.com';

    public const UNAVAILABLE = 'Shopify connection is not available right now. Please contact support.';

    public const SHOP_TAKEN = 'This Shopify store is already connected to another client. Contact support.';

    public function __construct(
        private ShopifyOAuthService $oauth,
    ) {}

    /**
     * Bind a new attempt to the client and return Shopify's consent URL.
     *
     * @param  User|null  $portalUser  set for a portal reconnect: only this user may finish it
     * @param  string|null  $returnUrl  portal page the callback returns to (portal reconnects only)
     *
     * @throws ShopifyConnectException with a message for the person connecting
     */
    public function begin(Session $session, Tenant $tenant, string $shopInput, ?User $portalUser = null, ?string $returnUrl = null): string
    {
        $shop = $this->oauth->normalizeShopDomain($shopInput);

        if (! $shop) {
            throw new ShopifyConnectException(self::INVALID_DOMAIN);
        }

        if (blank(config('services.shopify.client_id')) || blank(config('services.shopify.client_secret'))) {
            Log::error('Shopify app credentials are not configured.');

            throw new ShopifyConnectException(self::UNAVAILABLE);
        }

        // Said early so nobody is sent through Shopify for nothing; the callback checks it again.
        if (self::shopTakenByAnother($shop, $tenant)) {
            throw new ShopifyConnectException(self::SHOP_TAKEN);
        }

        $state = Str::random(40);

        $session->put(self::SESSION_KEY, array_filter([
            'state' => $state,
            'tenant_id' => $tenant->id,
            'shop' => $shop,
            'user_id' => $portalUser?->id,
            'return_url' => $portalUser ? $returnUrl : null,
        ], fn ($value): bool => $value !== null));

        return $this->oauth->buildAuthorizeUrl($shop, $state, route('onboarding.shopify.callback'));
    }

    /** One active client per shop: the domain decides whose data a signed shop webhook touches. */
    public static function shopTakenByAnother(string $shop, Tenant $tenant): bool
    {
        return Tenant::whereRaw('lower(shopify_shop_domain) = ?', [strtolower($shop)])
            ->where('status', 'active')
            ->whereKeyNot($tenant->id)
            ->exists();
    }
}
