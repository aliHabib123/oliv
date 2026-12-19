<?php

namespace App\Services\SignIn;

use App\Models\SignInSettings;
use App\Models\Tenant;

/**
 * Card 8.12: what a client's app build needs for sign-in, as the app repo's client config `sign_in`
 * (tool/src/client_config.dart, SignInConfig): `store_scheme` (the store's own sign-in callback
 * scheme), `google_ios_client_id` (registered as a URL scheme on iOS) and `apple` (the iOS Sign in
 * with Apple capability). Only what the client uses is set; [] when there is nothing to add. Our own
 * Google and Apple follow sign-in-options (OwnSignIn::offered()), so Google never comes without Apple.
 */
final class SignInBuild
{
    /** @return array{store_scheme?: string, google_ios_client_id?: string, apple?: true} */
    public static function config(Tenant $tenant): array
    {
        $settings = SignInSettings::for($tenant);

        if ($settings->path() === SignInSettings::PATH_STORE) {
            return filled($settings->store_callback_scheme) ? ['store_scheme' => $settings->store_callback_scheme] : [];
        }

        $offered = OwnSignIn::offered($settings);

        return array_filter([
            'google_ios_client_id' => $offered['google']['ios_client_id'] ?? null,
            'apple' => $offered['apple'] !== null ?: null,
        ], fn ($value) => $value !== null);
    }
}
