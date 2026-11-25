<?php

namespace App\Providers;

use App\Http\Middleware\ResolveCommerceContext;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(CommerceManager::class);

        // The current request's client store; tests can swap this binding for a fake.
        $this->app->bind(CommerceProvider::class, function ($app) {
            $tenant = $app['request']->attributes->get('tenant');

            if (! $tenant) {
                throw new CommerceException('No client resolved for this request.');
            }

            return $app->make(CommerceManager::class)->forTenant($tenant, $app['request']->attributes->get(ResolveCommerceContext::ATTRIBUTE));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (['catalog', 'orders'] as $name) {
            RateLimiter::for("commerce-{$name}", fn (Request $request) => Limit::perMinute(config("commerce.rate_limits.{$name}"))
                ->by($request->header('X-App-Key', '').'|'.$request->ip()));
        }

        RateLimiter::for('commerce-scoped-search', fn (Request $request) => $request->filled('collection_id') || $request->filled('collection_slug')
            ? Limit::perMinute(config('commerce.rate_limits.scoped_search'))->by($request->header('X-App-Key', '').'|'.$request->ip())
            : Limit::none());
    }
}
