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
 */
class EnsureOnboardingOpen
{
    public const ALLOW_OWNER = 'allow-owner';

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $tenant = $request->route('tenant');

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
