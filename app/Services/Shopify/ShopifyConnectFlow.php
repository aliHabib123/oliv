<?php

namespace App\Services\Shopify;

use App\Models\Tenant;
use App\Models\User;
use App\Services\Setup\SetupEditing;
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

    /** Card 8.3: why the client's last portal connect didn't finish, shown on that page until the next try. */
    public const FAILURE_KEY = 'shopify_connect_failure';

    public const INVALID_DOMAIN = 'Enter a valid Shopify store URL, e.g. your-store.myshopify.com';

    public const UNAVAILABLE = 'Shopify connection is not available right now. Please contact support.';

    public const SHOP_TAKEN = 'This Shopify store is already connected to another client. Contact support.';

    /** Card 10.12: the store step is closed after submitting; only the same store can be connected again. */
    public const OTHER_SHOP_CLOSED = 'Your app was sent to YottoCode with %s, so it can\'t move to a different store now. Reconnect %s, or ask us in Messages if you need to change stores.';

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

        // Card 10.12: said early; the callback checks it again.
        if (self::otherShopRefused($tenant, $shop, $portalUser ?? auth()->user())) {
            throw new ShopifyConnectException(self::otherShopMessage($tenant));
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
        $session->forget(self::FAILURE_KEY);

        $session->put(self::SESSION_KEY, array_filter([
            'state' => $state,
            'tenant_id' => $tenant->id,
            'shop' => $shop,
            'user_id' => $portalUser?->id,
            'return_url' => $portalUser ? $returnUrl : null,
        ], fn ($value): bool => $value !== null));

        return $this->oauth->buildAuthorizeUrl($shop, $state, route('onboarding.shopify.callback'));
    }

    /** Remember why a portal connect for this client didn't finish (card 8.3). */
    public static function rememberFailure(Session $session, int $tenantId, string $message): void
    {
        $session->put(self::FAILURE_KEY, ['tenant_id' => $tenantId, 'message' => $message]);
    }

    /** Why this client's last portal connect in this browser didn't finish, if it didn't. */
    public static function lastFailure(Session $session, Tenant $tenant): ?string
    {
        $failure = $session->get(self::FAILURE_KEY);

        return is_array($failure) && (int) ($failure['tenant_id'] ?? 0) === (int) $tenant->id && is_string($failure['message'] ?? null)
            ? $failure['message']
            : null;
    }

    public static function forgetFailure(Session $session): void
    {
        $session->forget(self::FAILURE_KEY);
    }

    /**
     * Card 10.12: while the client's store step is closed (sent to YottoCode, SetupEditing) a broken
     * connection can be fixed by connecting the same store again, never by moving to a different one.
     * Staff are never refused.
     */
    public static function otherShopRefused(Tenant $tenant, string $shop, ?User $user): bool
    {
        $current = self::canonicalDomain($tenant->shopify_shop_domain);

        return $current !== ''
            && $current !== self::canonicalDomain($shop)
            && ! app(SetupEditing::class)->mayEdit($user, $tenant, 'shopify');
    }

    public static function otherShopMessage(Tenant $tenant): string
    {
        $current = self::canonicalDomain($tenant->shopify_shop_domain);

        return sprintf(self::OTHER_SHOP_CLOSED, $current, $current);
    }

    /**
     * A shop domain as the connect flow stores it ("acme.myshopify.com"), however it was typed or
     * saved ("https://Acme.myshopify.com/", "acme"); anything that isn't a myshopify.com domain is
     * compared lower-cased and trimmed. Empty for none.
     */
    public static function canonicalDomain(?string $domain): string
    {
        $domain = (string) $domain;

        return app(ShopifyOAuthService::class)->normalizeShopDomain($domain) ?? strtolower(trim($domain));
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
