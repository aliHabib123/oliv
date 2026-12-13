<?php

namespace App\Support\Onboarding;

use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\URL;

/**
 * Onboarding links (card S1). Every onboarding page and form action is a temporary signed
 * URL bound to one client; the routes check the signature, so a client id in the path can't
 * be swapped. Once onboarding is complete the steps are locked (EnsureOnboardingOpen).
 */
final class OnboardingLink
{
    /** Each step's page, in order: the page of a client that finished N steps is STEPS[N]. */
    public const STEPS = [
        'onboarding.shopify.show',
        'onboarding.template.show',
        'onboarding.branding.show',
        'onboarding.categories.show',
        'onboarding.store-info.show',
    ];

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

    /**
     * The step the client stopped at (card 6.8); null once onboarding is complete or while the
     * client may not onboard (Tenant::mayOnboard(): a sign-up without an active subscription).
     */
    public static function resume(Tenant $tenant): ?string
    {
        if (! $tenant->mayOnboard()) {
            return null;
        }

        $connected = filled($tenant->shopify_shop_domain) && filled($tenant->shopify_admin_token);
        $route = self::STEPS[self::stepsDone(self::config($tenant), $connected)] ?? null;

        return $route ? self::to($route, $tenant) : null;
    }

    /**
     * Steps finished, read from what each step saves. A later step implies the earlier ones.
     *
     * 5 complete (onboarding.completed_at; saving store info completes onboarding),
     * 4 categories (categories.collection_ids), 3 branding (basic.app_name),
     * 2 template (onboarding.template.preset_id, card 6.13),
     * 1 store connected (Shopify domain + admin token).
     */
    public static function stepsDone(array $config, bool $connected): int
    {
        return match (true) {
            filled(Arr::get($config, 'onboarding.completed_at')) => count(self::STEPS),
            filled(Arr::get($config, 'categories.collection_ids')) => 4,
            filled(Arr::get($config, 'basic.app_name')) => 3,
            filled(Arr::get($config, 'onboarding.template.preset_id')) => 2,
            $connected => 1,
            default => 0,
        };
    }

    /** Card 6.13: the client saved a template (the Template step), so their Home screen has starter content. */
    public static function hasTemplate(Tenant $tenant): bool
    {
        return filled(Arr::get(self::config($tenant), 'onboarding.template.preset_id'));
    }

    public static function isCompleted(Tenant $tenant): bool
    {
        return filled(Arr::get(self::config($tenant), 'onboarding.completed_at'));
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

    private static function config(Tenant $tenant): array
    {
        return AppConfiguration::where('tenant_id', $tenant->id)->first()?->config ?? [];
    }
}
