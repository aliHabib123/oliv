<?php

namespace App\Http\Responses;

use App\Support\Onboarding\OnboardingLink;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Card 6.8: the owner of a signed-up client who signs in before finishing onboarding goes to the
 * step they stopped at, on a fresh link, so a closed success tab or an expired emailed link is
 * never a dead end. Staff-created clients are set up by staff in the portal: their owners go to
 * the dashboard (its checklist links to onboarding). A sign-up without an active subscription
 * gets no link (OnboardingLink::resume()); RequirePaidSignUp holds it if it never paid.
 */
class PortalLoginResponse implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = $request->user();
        $tenant = $user?->tenant;

        if ($tenant && OnboardingLink::isOwner($user, $tenant) && $tenant->signedUp() && ($step = OnboardingLink::resume($tenant))) {
            return redirect()->to($step);
        }

        return redirect()->intended(Filament::getUrl());
    }
}
