<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SubscriptionController;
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
 * A sign-up without an active subscription (Tenant::mayOnboard(), card 6.8) sees a page instead:
 * while Stripe hasn't confirmed the payment it checks again and opens the step once it has.
 * Staff-created clients have no subscription and are never held.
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

        if ($tenant instanceof Tenant && ! $tenant->mayOnboard()) {
            return self::paymentHold($request, $tenant);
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

    /** Card 6.8: the page a sign-up without an active subscription sees instead of onboarding. */
    public static function paymentHold(Request $request, Tenant $tenant): Response
    {
        $pending = $tenant->subscriptions()->where('status', 'pending_payment')->latest('id')->first();

        return response()->view('onboarding.confirming-payment', [
            'tenant' => $tenant,
            'paymentUrl' => $pending ? SubscriptionController::paymentUrl($pending) : null,
        ], $request->isMethod('GET') ? 200 : 409);
    }
}
