<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Support\Onboarding\OnboardingLink;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Completed onboarding is locked: its steps send the client to the portal and save nothing.
 * The client's owner or staff, signed in to the portal, may still reconnect Shopify (`allow-owner`).
 * While a store reset (card 6.6) is waiting to run, every step shows a holding page that opens
 * the step once the reset is done, so nothing is saved into data about to be deleted.
 * A sign-up whose payment Stripe hasn't confirmed yet sees a page that opens the step once it is
 * (card 6.8); staff-created clients are never waiting for payment.
 */
class EnsureOnboardingOpen
{
    public const ALLOW_OWNER = 'allow-owner';

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $tenant = $request->route('tenant');

        if ($tenant instanceof Tenant && $tenant->storeResetPending()) {
            return response()->view('onboarding.resetting', ['tenant' => $tenant], $request->isMethod('GET') ? 200 : 409);
        }

        if ($tenant instanceof Tenant && OnboardingLink::awaitingPayment($tenant)) {
            return response()->view('onboarding.confirming-payment', [
                'tenant' => $tenant,
                'subscription' => $tenant->subscriptions()->where('status', 'pending_payment')->latest('id')->first(),
            ], $request->isMethod('GET') ? 200 : 409);
        }

        if (! $tenant instanceof Tenant || ! OnboardingLink::isCompleted($tenant)) {
            return $next($request);
        }

        if ($mode === self::ALLOW_OWNER && OnboardingLink::mayReconnect($request->user(), $tenant)) {
            return $next($request);
        }

        return redirect('/admin')
            ->with('status', 'Onboarding is already complete. Manage your app in the portal.');
    }
}
