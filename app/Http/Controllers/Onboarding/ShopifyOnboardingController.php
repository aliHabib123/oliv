<?php

namespace App\Http\Controllers\Onboarding;

use App\Filament\Pages\Settings\StoreDetails;
use App\Http\Controllers\Controller;
use App\Jobs\CheckStoreMarkets;
use App\Jobs\CheckStoreSignIn;
use App\Jobs\RegisterStoreWebhooks;
use App\Models\Tenant;
use App\Services\Commerce\Shopify\ShopifyGrantedScopes;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepClosed;
use App\Services\Shopify\ShopifyConnectException;
use App\Services\Shopify\ShopifyConnectFlow;
use App\Services\Shopify\ShopifyOAuthService;
use App\Support\Onboarding\OnboardingLink;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;

class ShopifyOnboardingController extends Controller
{
    public function __construct(
        private ShopifyOAuthService $oauth,
        private ShopifyConnectFlow $connectFlow,
        private ShopifyGrantedScopes $grantedScopes,
    ) {}

    public const SHOP_TAKEN = ShopifyConnectFlow::SHOP_TAKEN;

    public const NOT_ALLOWED = 'Only the client\'s owner or YottoCode staff can reconnect Shopify. Sign in with that account and try again.';

    public const CATALOG_MISSING = 'Your store is connected, but we could not set up catalog access automatically. Our team will follow up.';

    // Card 8.3: what the client reads when Shopify sends them back without connecting.
    public const DECLINED = 'The request wasn\'t approved in Shopify. Try again, and approve YottoCode when Shopify asks.';

    public const SHOPIFY_STOPPED = 'Shopify stopped the connection before it finished. Check you\'re signed in to Shopify with an account that can install apps, then try again.';

    public const EXPIRED = 'This connection attempt timed out or was finished in a different browser. Try again in the browser where you\'re signed in to your Shopify store.';

    public const UNVERIFIED = 'We couldn\'t confirm that answer came from Shopify, so nothing was changed. Try again.';

    public const INCOMPLETE = 'Shopify sent you back before the connection finished. Try again.';

    public const WRONG_SHOP = 'Shopify answered for a different store than %s. Check which Shopify account you\'re signed in with in this browser, then try again.';

    public const MISSING_ACCESS = 'Some of the access your app needs wasn\'t approved in Shopify, so nothing was changed. Try again and approve everything YottoCode asks for, signed in as the store owner or as staff allowed to install apps.';

    public const TOKEN_FAILED = 'Shopify didn\'t finish connecting your store. Wait a minute and try again. If it keeps happening, contact support.';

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
     *
     * Card 8.3: every return that doesn't connect the store lands back where the client started
     * (the Connect store step or the portal page) with a plain message and a Try again button,
     * and is logged once for staff with a reason (never the code, state or HMAC).
     */
    public function callback(Request $request): RedirectResponse|View
    {
        $session = $request->session()->pull(ShopifyConnectFlow::SESSION_KEY);
        $session = is_array($session) ? $session : null;
        $shop = $request->query('shop');
        $code = $request->query('code');
        $state = $request->query('state');
        $error = $request->query('error');

        // No attempt in this browser: it expired, or Shopify sent the client back to another browser.
        if ($session === null) {
            return $this->failWithoutAttempt($request, is_string($error) ? 'shopify_error_no_attempt' : 'no_attempt', [
                'shop' => is_string($shop) ? $shop : null,
                'error' => is_string($error) ? $error : null,
            ]);
        }

        // Shopify came back without connecting: the client declined, or Shopify stopped it.
        if (is_string($error) && $error !== '') {
            return $this->failRedirect($session, $error === 'access_denied' ? 'declined' : 'shopify_error',
                $error === 'access_denied' ? self::DECLINED : self::SHOPIFY_STOPPED, [
                    'error' => Str::limit($error, 100, ''),
                    'error_description' => is_string($request->query('error_description')) ? Str::limit($request->query('error_description'), 300) : null,
                ]);
        }

        // CSRF / session binding check.
        if (! is_string($state) || ! hash_equals((string) ($session['state'] ?? ''), $state)) {
            return $this->failRedirect($session, 'bad_state', self::EXPIRED);
        }

        // Verify the request genuinely came from Shopify before trusting anything else in it.
        if (! $this->oauth->verifyHmac($request->query())) {
            return $this->failRedirect($session, 'hmac_mismatch', self::UNVERIFIED);
        }

        $tenant = Tenant::find($session['tenant_id'] ?? null);

        if (! $tenant || ! is_string($shop) || ! is_string($code) || $code === '') {
            return $this->failRedirect($session, 'incomplete', self::INCOMPLETE);
        }

        if ($this->oauth->normalizeShopDomain($shop) !== ($session['shop'] ?? null)) {
            return $this->failRedirect($session, 'wrong_shop', sprintf(self::WRONG_SHOP, $session['shop'] ?? 'the store you entered'), [
                'returned_shop' => $shop,
            ]);
        }

        // From here on use the canonical domain stored for the attempt, never the raw query value.
        $shop = $session['shop'];

        if (self::fromPortal($session)) {
            // Only the person who started it, still signed in and still allowed, may finish it.
            $user = $request->user();

            if (! $user || (int) $user->id !== (int) ($session['user_id'] ?? 0) || ! OnboardingLink::mayReconnect($user, $tenant)) {
                return $this->failRedirect($session, 'not_allowed', self::NOT_ALLOWED);
            }
        } elseif (! $this->mayConnect($request, $tenant)) {
            // Checked again here: the client may have been connected since the attempt started.
            return $this->failRedirect($session, 'already_connected', self::ALREADY_CONNECTED);
        }

        // Card 10.12: after submitting, only the same store may be connected again.
        if (ShopifyConnectFlow::otherShopRefused($tenant, $shop, $request->user())) {
            return $this->failRedirect($session, 'other_shop_closed', ShopifyConnectFlow::otherShopMessage($tenant));
        }

        if (ShopifyConnectFlow::shopTakenByAnother($shop, $tenant)) {
            return $this->failRedirect($session, 'shop_taken', self::SHOP_TAKEN);
        }

        $tokens = $this->oauth->exchangeCodeForToken($shop, $code);

        if (! $tokens) {
            return $this->failRedirect($session, 'token_exchange_failed', self::TOKEN_FAILED);
        }

        // Shopify lets the approval screen be edited: connect only with all the access the app needs
        // (refused only when Shopify confirms a scope is missing; see ShopifyGrantedScopes).
        $missing = $this->grantedScopes->confirmedMissing($tenant, $shop, $tokens['access_token'], (string) $tokens['scope']);

        if ($missing !== []) {
            return $this->failRedirect($session, 'missing_scopes', self::MISSING_ACCESS, ['missing_scopes' => $missing]);
        }

        $storefrontToken = $this->oauth->createStorefrontToken($shop, $tokens['access_token']);

        $connect = function () use ($tenant, $shop, $tokens, $storefrontToken): void {
            $this->oauth->storeCredentials($tenant, $shop, $tokens, $storefrontToken);

            // Now on the platform app: a leftover custom app's secret would reject the platform-signed webhooks (card 3.16).
            if (filled($tenant->shopify_client_secret) || filled($tenant->shopify_client_id)) {
                Log::info('Shopify OAuth connect: custom app credentials cleared', ['tenant_id' => $tenant->id]);
            }

            $tenant->forceFill(['shopify_connected_at' => now(), 'shopify_client_secret' => null, 'shopify_client_id' => null])->save();
        };

        // Card 10.12: saved with the step's check (a reopened store step records the change); while
        // the step is closed the same store may still be connected again, never another.
        try {
            app(SetupEditing::class)->saving($request->user(), $tenant, 'shopify', $connect);
        } catch (SetupStepClosed) {
            if (ShopifyConnectFlow::otherShopRefused($tenant, $shop, $request->user())) {
                return $this->failRedirect($session, 'other_shop_closed', ShopifyConnectFlow::otherShopMessage($tenant));
            }

            $connect();
        }
        RegisterStoreWebhooks::dispatch($tenant->id);
        CheckStoreSignIn::dispatch($tenant->id);
        CheckStoreMarkets::dispatch($tenant->id);
        ShopifyConnectFlow::forgetFailure($request->session());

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

    /**
     * Back to where the attempt started with a plain message: the portal page (a notice, and the
     * message stays on the page next to "Try again") or the Connect store step (the message above
     * the form, the address filled in, the button reading "Try again").
     *
     * @param  array<string, mixed>  $context  extra details for staff; never secrets
     */
    private function failRedirect(array $session, string $reason, string $message, array $context = []): RedirectResponse
    {
        $tenant = isset($session['tenant_id']) ? Tenant::find($session['tenant_id']) : null;

        self::logFailure($reason, [
            'tenant_id' => $tenant?->id,
            'shop' => $session['shop'] ?? null,
            'from' => self::fromPortal($session) ? 'portal' : 'onboarding',
        ] + $context);

        if (self::fromPortal($session)) {
            if ($tenant) {
                ShopifyConnectFlow::rememberFailure(request()->session(), $tenant->id, $message);
            }

            Notification::make()->danger()->title('Shopify was not reconnected')->body($message)->send();

            return redirect()->to($session['return_url']);
        }

        if (! $tenant) {
            return redirect()->route('subscriptions.index')->withErrors(['shop_domain' => $message]);
        }

        return redirect()->to(self::signedShowUrl($tenant))
            ->withInput(['shop_domain' => $session['shop'] ?? ''])
            ->withErrors(['shop_domain' => $message]);
    }

    /**
     * No attempt in this browser's session to go back to. A signed-in client goes back to their
     * Shopify connection in the portal; anyone else gets a short page saying how to start again.
     *
     * @param  array<string, mixed>  $context
     */
    private function failWithoutAttempt(Request $request, string $reason, array $context): RedirectResponse|View
    {
        $user = $request->user();
        $tenant = $user?->tenant_id ? Tenant::find($user->tenant_id) : null;

        self::logFailure($reason, ['tenant_id' => $tenant?->id, 'user_id' => $user?->id] + $context);

        if ($user && $tenant && StoreDetails::canAccess()) {
            ShopifyConnectFlow::rememberFailure($request->session(), $tenant->id, self::EXPIRED);
            Notification::make()->danger()->title('Shopify was not connected')->body(self::EXPIRED)->send();

            return redirect()->to(StoreDetails::getUrl());
        }

        if ($user) {
            Notification::make()->danger()->title('Shopify was not connected')->body(self::EXPIRED)->send();

            return redirect()->to(Filament::getUrl());
        }

        return view('onboarding.shopify-expired', ['message' => self::EXPIRED]);
    }

    /** @param  array<string, mixed>  $context */
    private static function logFailure(string $reason, array $context): void
    {
        Log::warning('Shopify connect did not finish', ['reason' => $reason] + array_filter($context, fn ($value): bool => $value !== null));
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
