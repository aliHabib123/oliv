<?php

namespace App\Http\Responses;

use App\Filament\Pages\Setup;
use App\Services\Setup\SetupChecklist;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Livewire\Features\SupportRedirects\Redirector;

/**
 * Card 8.2: a client user whose critical setup steps aren't all done lands on Setup, the numbered
 * list whose current step opens the onboarding step they stopped at (replacing card 6.8's direct
 * jump into the wizard), so a closed success tab or an expired emailed link is never a dead end.
 * Everyone else, and staff always, goes where they were heading or to the Overview. A sign-up that
 * never paid is held by RequirePaidSignUp on the way in.
 */
class PortalLoginResponse implements LoginResponse
{
    public function toResponse($request): RedirectResponse|Redirector
    {
        $tenant = $request->user()?->tenant;

        if ($tenant && Setup::shownToClient() && ! app(SetupChecklist::class)->criticalComplete($tenant)) {
            return redirect()->to(Setup::getUrl());
        }

        return redirect()->intended(Filament::getUrl());
    }
}
