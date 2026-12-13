<?php

namespace App\Http\Controllers\Onboarding;

use App\Http\Controllers\Controller;
use App\Jobs\RegisterStoreWebhooks;
use App\Models\Tenant;
use App\Services\Shopify\ShopifyConnectException;
use App\Services\Shopify\ShopifyConnectFlow;
use App\Services\Shopify\ShopifyOAuthService;
use App\Support\Onboarding\OnboardingLink;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class ShopifyOnboardingController extends Controller
{
    public function __construct(
        private ShopifyOAuthService $oauth,
        private ShopifyConnectFlow $connectFlow,
    ) {}

    public const SHOP_TAKEN = ShopifyConnectFlow::SHOP_TAKEN;

    public const NOT_ALLOWED = 'Only the client\'s owner or YottoCode staff can reconnect Shopify. Sign in with that account and try again.';

    public const CATALOG_MISSING = 'Your store is connected, but we could not set up catalog access automatically. Our team will follow up.';

    public const ALREADY_CONNECTED = 'This client is already connected to a Shopify store. To connect a different store, the client\'s owner signs in to the portal and uses Reconnect Shopify on Store details, or contact support.';

    /**
     * Step 1 of onboarding — connect the tenant's Shopify store.
     * Reached via a signed URL after successful subscription payment.
     */
    public function show(Request $request, Tenant $tenant): View
    {
        return view('onboarding.shopify', [
            'tenant' => $tenant,
            'connected' => filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token),
            'canConnect' => $this->mayConnect($request, $tenant),
            'connectUrl' => self::signedConnectUrl($tenant),
        ]);
    }

    /**
     * Validate the entered shop domain and redirect to Shopify's consent screen.
     */
    public function connect(Request $request, Tenant $tenant): RedirectResponse
    {
        if (! $this->mayConnect($request, $tenant)) {
            return redirect()->to(self::signedShowUrl($tenant))->withErrors(['shop_domain' => self::ALREADY_CONNECTED]);
        }

        $validated = $request->validate([
            'shop_domain' => ['required', 'string', 'max:255'],
        ]);

        try {
            $url = $this->connectFlow->begin($request->session(), $tenant, $validated['shop_domain']);
        } catch (ShopifyConnectException $e) {
            return back()->withInput()->withErrors(['shop_domain' => $e->getMessage()]);
        }

        return redirect()->away($url);
    }

    /**
     * OAuth callback: verify, exchange the code for tokens, and persist them. An attempt started
     * from the portal ("Reconnect Shopify", card 6.3) returns to that portal page with a notice;
     * one started from onboarding continues onboarding.
     */
    public function callback(Request $request): RedirectResponse
    {
        $session = $request->session()->pull(ShopifyConnectFlow::SESSION_KEY);
        $session = is_array($session) ? $session : null;
        $shop = $request->query('shop');
        $code = $request->query('code');
        $state = $request->query('state');

        // CSRF / session binding check.
        if ($session === null
            || ! is_string($state)
            || ! hash_equals((string) ($session['state'] ?? ''), $state)
            || ($session['shop'] ?? null) !== $shop) {
            return $this->failRedirect($session, 'The connection request expired or was invalid. Please try again.');
        }

        $tenant = Tenant::find($session['tenant_id'] ?? null);

        if (! $tenant || ! is_string($shop) || ! is_string($code)) {
            return $this->failRedirect($session, 'We could not complete the connection. Please try again.');
        }

        if (self::fromPortal($session)) {
            // Only the person who started it, still signed in and still allowed, may finish it.
            $user = $request->user();

            if (! $user || (int) $user->id !== (int) ($session['user_id'] ?? 0) || ! OnboardingLink::mayReconnect($user, $tenant)) {
                Log::warning('Shopify OAuth callback refused: portal reconnect by another user', ['shop' => $shop, 'tenant_id' => $tenant->id]);

                return $this->failRedirect($session, self::NOT_ALLOWED);
            }
        } elseif (! $this->mayConnect($request, $tenant)) {
            // Checked again here: the client may have been connected since the attempt started.
            Log::warning('Shopify OAuth callback refused: client already connected', ['shop' => $shop, 'tenant_id' => $tenant->id]);

            return $this->failRedirect($session, self::ALREADY_CONNECTED);
        }

        // Verify the request genuinely came from Shopify.
        if (! $this->oauth->verifyHmac($request->query())) {
            Log::warning('Shopify OAuth callback HMAC verification failed', ['shop' => $shop, 'tenant_id' => $tenant->id]);

            return $this->failRedirect($session, 'Could not verify the response from Shopify. Please try again.');
        }

        if (ShopifyConnectFlow::shopTakenByAnother($shop, $tenant)) {
            Log::warning('Shopify OAuth callback refused: shop already used by another client', ['tenant_id' => $tenant->id]);

            return $this->failRedirect($session, self::SHOP_TAKEN);
        }

        $tokens = $this->oauth->exchangeCodeForToken($shop, $code);

        if (! $tokens) {
            return $this->failRedirect($session, 'Shopify rejected the connection. Please try again.');
        }

        $storefrontToken = $this->oauth->createStorefrontToken($shop, $tokens['access_token']);

        $this->oauth->storeCredentials($tenant, $shop, $tokens, $storefrontToken);

        // Now on the platform app: a leftover custom app's secret would reject the platform-signed webhooks (card 3.16).
        if (filled($tenant->shopify_client_secret) || filled($tenant->shopify_client_id)) {
            Log::info('Shopify OAuth connect: custom app credentials cleared', ['tenant_id' => $tenant->id]);
        }

        $tenant->forceFill(['shopify_connected_at' => now(), 'shopify_client_secret' => null, 'shopify_client_id' => null])->save();
        RegisterStoreWebhooks::dispatch($tenant->id);

        Log::info('Shopify store connected for tenant', [
            'tenant_id' => $tenant->id,
            'shop' => $shop,
            'storefront_token' => $storefrontToken ? 'created' : 'missing',
            'from' => self::fromPortal($session) ? 'portal' : 'onboarding',
        ]);

        if (self::fromPortal($session)) {
            $notice = $storefrontToken
                ? Notification::make()->success()->title('Shopify reconnected')->body("Your app now uses {$shop}.")
                : Notification::make()->warning()->title('Shopify reconnected, catalog access missing')->body(self::CATALOG_MISSING);
            $notice->send();

            return redirect()->to($session['return_url']);
        }

        // Storefront token is required for the app's catalog; if it failed, keep the
        // merchant on the Shopify step with a warning instead of advancing.
        if (! $storefrontToken) {
            return redirect()
                ->to(self::signedShowUrl($tenant))
                ->with('warning', self::CATALOG_MISSING);
        }

        return redirect()->to(TemplateController::signedShowUrl($tenant));
    }

    /**
     * A client with an admin token is connected; only its owner or staff, signed in to the
     * portal, may replace the store (stops a Shopify-connection takeover from an onboarding link).
     */
    private function mayConnect(Request $request, Tenant $tenant): bool
    {
        return blank($tenant->shopify_admin_token) || OnboardingLink::mayReconnect($request->user(), $tenant);
    }

    private static function fromPortal(?array $session): bool
    {
        return is_string($session['return_url'] ?? null) && filled($session['user_id'] ?? null);
    }

    private function failRedirect(?array $session, string $message): RedirectResponse
    {
        if (self::fromPortal($session)) {
            Notification::make()->danger()->title('Shopify was not reconnected')->body($message)->send();

            return redirect()->to($session['return_url']);
        }

        $tenant = isset($session['tenant_id']) ? Tenant::find($session['tenant_id']) : null;

        if (! $tenant) {
            return redirect()->route('subscriptions.index')->withErrors(['shop_domain' => $message]);
        }

        return redirect()->to(self::signedShowUrl($tenant))->withErrors(['shop_domain' => $message]);
    }

    /**
     * Generate a signed URL for the onboarding step (prevents tenant enumeration).
     */
    public static function signedShowUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.shopify.show', $tenant);
    }

    public static function signedConnectUrl(Tenant $tenant): string
    {
        return OnboardingLink::to('onboarding.shopify.connect', $tenant);
    }
}
