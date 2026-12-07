<?php

namespace App\Http\Middleware;

use App\Support\Onboarding\OnboardingLink;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 6.8: the portal is for clients that paid. Users of a sign-up Stripe never confirmed
 * (waiting for payment, or abandoned) go to onboarding's payment page, which opens setup once
 * the payment is confirmed. Past-due and cancelled clients that did pay keep the portal (to fix
 * the payment and see their data); staff and staff-created clients are never held. Signing out
 * is always allowed (the hold page has a sign-out button).
 */
class RequirePaidSignUp
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $tenant = $user?->tenant;

        if ($tenant && ! $request->routeIs('filament.*.auth.logout') && ! $user->hasRole('super_admin') && $tenant->neverPaid()) {
            return redirect()->to(OnboardingLink::start($tenant));
        }

        return $next($request);
    }
}
