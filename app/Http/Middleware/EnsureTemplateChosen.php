<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Onboarding\TemplateController;
use App\Models\Tenant;
use App\Support\Onboarding\OnboardingLink;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 6.13: Branding, Categories, Store info and Finish need the Template step first, so a
 * skipped step can never end with an empty Home screen. A client without a saved template is
 * sent to the Template step. A finished onboarding is left alone (its steps are locked by
 * EnsureOnboardingOpen, and Finish stays viewable).
 */
class EnsureTemplateChosen
{
    public function handle(Request $request, Closure $next): Response
    {
        $tenant = $request->route('tenant');

        if ($tenant instanceof Tenant && ! OnboardingLink::isCompleted($tenant) && ! OnboardingLink::hasTemplate($tenant)) {
            return redirect()->to(TemplateController::signedShowUrl($tenant));
        }

        return $next($request);
    }
}
