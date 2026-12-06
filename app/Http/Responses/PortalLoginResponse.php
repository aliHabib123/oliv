<?php

namespace App\Http\Responses;

use App\Support\Onboarding\OnboardingLink;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Card 6.8: an owner who signs in before finishing onboarding goes to the step they stopped at,
 * on a fresh link, so a closed success tab or an expired emailed link is never a dead end.
 */
class PortalLoginResponse implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $user = $request->user();
        $tenant = $user?->tenant;

        if ($tenant && OnboardingLink::isOwner($user, $tenant) && ($step = OnboardingLink::resume($tenant))) {
            return redirect()->to($step);
        }

        return redirect()->intended(Filament::getUrl());
    }
}
