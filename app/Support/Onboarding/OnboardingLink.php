<?php

namespace App\Support\Onboarding;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * Onboarding links (card S1). Every onboarding page and form action is a temporary signed
 * URL bound to one client; the routes check the signature, so a client id in the path can't
 * be swapped. Once onboarding is complete the steps are locked (EnsureOnboardingOpen).
 */
final class OnboardingLink
{
    public static function to(string $route, Tenant $tenant): string
    {
        return URL::temporarySignedRoute(
            $route,
            now()->addHours(config('onboarding.link_ttl_hours', 72)),
            ['tenant' => $tenant->id],
        );
    }

    /** The first step: where signup and staff links point. */
    public static function start(Tenant $tenant): string
    {
        return self::to('onboarding.shopify.show', $tenant);
    }

    public static function isCompleted(Tenant $tenant): bool
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->first()?->config ?? [];

        return filled($config['onboarding']['completed_at'] ?? null);
    }

    /** May replace the client's connected Shopify store: its owner, or staff. */
    public static function mayReconnect(?User $user, Tenant $tenant): bool
    {
        return self::isOwner($user, $tenant) || (bool) $user?->hasRole('super_admin');
    }

    /** A signed-in portal user with the owner role on this client. */
    public static function isOwner(?User $user, Tenant $tenant): bool
    {
        return $user !== null
            && $user->hasRole('owner')
            && $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $tenant->id;
    }
}
