<?php

namespace App\Providers;

use App\Filament\Navigation\SetupLockedNavigation;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Responses\CustomerError;
use App\Http\Responses\PortalLoginResponse;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Countries\ClientCountriesMemo;
use App\Services\Home\StarterHome;
use App\Services\Overview\StaffOverview;
use App\Services\Setup\SetupChecklist;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupRules;
use App\Services\Setup\SetupStatusMemo;
use BladeUI\Icons\Factory as IconFactory;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Navigation\NavigationManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CommerceManager::class);

        // One snapshot of every client per request, shared by the three staff Overview widgets.
        $this->app->scoped(StaffOverview::class);
        $this->app->scoped(StarterHome::class);

        // The current request's client store; tests can swap this binding for a fake.
        $this->app->bind(CommerceProvider::class, function ($app) {
            $tenant = $app['request']->attributes->get('tenant');

            if (! $tenant) {
                throw new CommerceException('No client resolved for this request.');
            }

            return $app->make(CommerceManager::class)->forTenant($tenant, $app['request']->attributes->get(ResolveCommerceContext::ATTRIBUTE));
        });

        // Card 6.8: owners who haven't finished onboarding sign in to the step they stopped at.
        $this->app->bind(LoginResponse::class, PortalLoginResponse::class);
        // Card 8.2: the sidebar shows locked items while a client's setup isn't done.
        $this->app->scoped(NavigationManager::class, fn (): NavigationManager => new SetupLockedNavigation);
        // Card 8.2: the Setup statuses of one request; cleared between queue jobs and requests.
        $this->app->scoped(SetupStatusMemo::class);
        // Card 10.10: staff's Setup rules, read once per request.
        $this->app->scoped(SetupRules::class);
        // Card 10.12: which Setup steps a client may change, read once per request.
        $this->app->scoped(SetupEditing::class);
        // Card 9.3 QA: a client's countries, read once per request; cleared between queue jobs and requests.
        $this->app->scoped(ClientCountriesMemo::class);

        // Icons heroicons doesn't have (resources/svg), used as "yc-<name>", e.g. the welcome
        // screens' leaf icon.
        $this->callAfterResolving(IconFactory::class, function (IconFactory $icons): void {
            $icons->add('yottocode', ['path' => resource_path('svg'), 'prefix' => 'yc']);
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Livewire serves temporary uploads for previews from the portal's domain: never SVG
        // (it can carry script). Uploaded images are JPEG, PNG or WebP only.
        config(['livewire.temporary_file_upload.preview_mimes' => array_values(array_diff(
            config('livewire.temporary_file_upload.preview_mimes', ['png', 'gif', 'bmp', 'jpg', 'jpeg', 'webp']),
            ['svg'],
        ))]);

        foreach (['catalog', 'orders'] as $name) {
            RateLimiter::for("commerce-{$name}", fn (Request $request) => Limit::perMinute(config("commerce.rate_limits.{$name}"))
                ->by(self::clientKey($request).'|'.$request->ip()));
        }

        // Failed contact checks per order are counted in OrderController, on the order's own id.
        RateLimiter::for('commerce-order-status', fn (Request $request) => Limit::perMinute(config('commerce.rate_limits.order_status'))
            ->by(self::clientKey($request).'|'.$request->ip()));

        $this->customerRateLimits();

        // Card 6.8: sign-up passwords (and Filament's password resets). Production also refuses
        // passwords found in known breaches.
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->letters()->numbers()->uncompromised()
            : Password::min(8));

        // Card 8.2: a save that can change a Setup step forgets the client's step statuses.
        SetupChecklist::watch();
        // Card 10.12: a status, submission or reopening saved forgets which steps are closed.
        SetupEditing::watch();

        RateLimiter::for('commerce-scoped-search', fn (Request $request) => $request->filled('collection_id') || $request->filled('collection_slug')
            ? Limit::perMinute(config('commerce.rate_limits.scoped_search'))->by(self::clientKey($request).'|'.$request->ip())
            : Limit::none());
    }

    /**
     * Customer account and landing page limits answer in the customer/v1 error shape (rate_limited + retry_after).
     */
    private function customerRateLimits(): void
    {
        $limit = fn (Limit $limit) => $limit->response(fn (Request $request, array $headers) => CustomerError::make(
            $request, 'rate_limited', 429, retryAfter: (int) ($headers['Retry-After'] ?? 60), headers: $headers,
        ));
        $config = fn (string $name) => (int) config("commerce.customer_rate_limits.{$name}");
        // Before validation: a non-string email gets an empty key and then a 422.
        $email = fn (Request $request) => is_string($value = $request->input('email')) ? mb_strtolower(trim($value)) : '';

        // Landing pages (/v1/landing-pages/*) share the catalog's limit and answer in the customer/v1 shape.
        RateLimiter::for('signup', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('landing-pages', fn (Request $request) => $limit(Limit::perMinute(config('commerce.rate_limits.catalog'))
            ->by('landing-pages|'.self::clientKey($request).'|'.$request->ip())));

        RateLimiter::for('customer', fn (Request $request) => $limit(Limit::perMinute($config('customer'))
            ->by('customer|'.self::clientKey($request).'|'.$request->ip())));

        RateLimiter::for('customer-login', fn (Request $request) => $limit(Limit::perMinute($config('login'))
            ->by('customer-login|'.self::clientKey($request).'|'.$request->ip().'|'.$email($request))));

        RateLimiter::for('customer-signup', fn (Request $request) => $limit(Limit::perMinute($config('signup'))
            ->by('customer-signup|'.self::clientKey($request).'|'.$request->ip())));

        // Per email and IP, plus a looser cap per email, so others can't use up a shopper's resets.
        RateLimiter::for('customer-password-reset', fn (Request $request) => [
            $limit(Limit::perHour($config('password_reset'))
                ->by('customer-password-reset|'.self::clientKey($request).'|'.$request->ip().'|'.$email($request))),
            $limit(Limit::perHour($config('password_reset_per_email'))
                ->by('customer-password-reset-email|'.self::clientKey($request).'|'.$email($request))),
        ]);

        // Failed logins per email from any IP and current-password checks: LoginThrottle.
    }

    /**
     * Rate limits count per client, not per X-App-Key spelling (ResolveTenantFromAppKey runs
     * first, see bootstrap/app.php). The lowercased header is only a fallback.
     */
    private static function clientKey(Request $request): string
    {
        $tenant = $request->attributes->get('tenant');

        return $tenant ? 'client:'.$tenant->id : 'key:'.strtolower((string) $request->header('X-App-Key', ''));
    }
}
