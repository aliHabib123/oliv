<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Services\Setup\SetupEditing;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Card 10.12: a sign-up wizard step whose Setup step was sent to YottoCode (SetupEditing) saves
 * nothing: its page and its form send the client to the portal, where the step shows as sent with
 * "Ask for a change". Staff signed in to the portal are never held. Used as
 * `EnsureSetupStepOpen::class.':template'`.
 */
class EnsureSetupStepOpen
{
    public const MESSAGE = 'Your app was sent to YottoCode, so this step can\'t be changed now. Ask us in Messages if you need a change.';

    public function handle(Request $request, Closure $next, string $step): Response
    {
        $tenant = $request->route('tenant');

        if (! $tenant instanceof Tenant || app(SetupEditing::class)->mayEdit($request->user(), $tenant, $step)) {
            return $next($request);
        }

        return redirect('/admin')->with('status', self::MESSAGE);
    }
}
