<?php

namespace App\Services\SignIn;

use App\Models\SignInSettings;

/**
 * Card 8.12 path 2: our own Google and Apple sign-in, for stores without their own sign-in page.
 * The formats of the ids the client enters, and what is still missing for the app to offer them.
 *
 * App Store rule (guideline 4.8): an iOS app that offers Google sign-in must also offer Sign in
 * with Apple, so Google can't be on without Apple.
 */
final class OwnSignIn
{
    public const GOOGLE_CLIENT_ID = '/^\d+-[a-z0-9]+\.apps\.googleusercontent\.com$/';

    public const APPLE_SERVICES_ID = '/^[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+$/';

    /** Team ID and Key ID: 10 capital letters and digits. */
    public const APPLE_TEN_CHARACTERS = '/^[A-Z0-9]{10}$/';

    /** An Android application id, e.g. com.yourstore.app. */
    public const ANDROID_PACKAGE = '/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/';

    public const APPLE_REQUIRED = 'Apple requires Sign in with Apple in iPhone apps that offer Google sign-in. Turn on Apple too.';

    /** Where Apple sends shoppers back after signing in on Android (set on the Services ID). */
    public static function appleReturnUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/customer/social-login/apple/callback';
    }

    /** The host Apple must know for that return URL. */
    public static function appleDomain(): string
    {
        return (string) parse_url(self::appleReturnUrl(), PHP_URL_HOST);
    }

    /** Null when `$pem` is an Apple .p8 key (an EC P-256 private key), else what is wrong with it. */
    public static function applePrivateKeyProblem(string $pem): ?string
    {
        $key = @openssl_pkey_get_private(self::normalizeKey($pem));
        $details = $key === false ? false : openssl_pkey_get_details($key);

        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            return 'This isn\'t a Sign in with Apple key. Open the .p8 file in a text editor and paste everything, including the BEGIN and END lines.';
        }

        return null;
    }

    public static function normalizeKey(string $pem): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $pem))."\n";
    }

    /**
     * What the app needs to show our Google and Apple buttons (GET /v1/customer/sign-in-options),
     * each null when it isn't on. Neither is offered while the saved settings are incomplete, so
     * Google never shows without Apple.
     *
     * @return array{google: ?array{ios_client_id: string, android_client_id: string, web_client_id: string}, apple: ?array{services_id: string, redirect_uri: string}}
     */
    public static function offered(SignInSettings $settings): array
    {
        $complete = $settings->exists && $settings->saved_at !== null && self::missing($settings) === [];

        return [
            'google' => $complete && $settings->google_enabled ? [
                'ios_client_id' => $settings->google_ios_client_id,
                'android_client_id' => $settings->google_android_client_id,
                'web_client_id' => $settings->google_web_client_id,
            ] : null,
            'apple' => $complete && $settings->apple_enabled ? [
                'services_id' => $settings->apple_services_id,
                'redirect_uri' => self::appleReturnUrl(),
            ] : null,
        ];
    }

    /**
     * What is missing for the app to offer our sign-in as saved; [] when complete.
     *
     * @return list<string>
     */
    public static function missing(SignInSettings $settings): array
    {
        $missing = [];

        if ($settings->google_enabled) {
            foreach (['google_ios_client_id' => 'Google iOS client ID', 'google_android_client_id' => 'Google Android client ID', 'google_web_client_id' => 'Google web client ID'] as $column => $name) {
                if (blank($settings->{$column})) {
                    $missing[] = $name;
                }
            }

            if (! $settings->apple_enabled) {
                $missing[] = 'Sign in with Apple (needed with Google)';
            }
        }

        if ($settings->apple_enabled) {
            foreach (['apple_services_id' => 'Apple Services ID', 'apple_team_id' => 'Apple Team ID', 'apple_key_id' => 'Apple Key ID', 'android_package' => 'Android app package name'] as $column => $name) {
                if (blank($settings->{$column})) {
                    $missing[] = $name;
                }
            }

            if (! $settings->hasApplePrivateKey()) {
                $missing[] = 'Apple private key';
            }
        }

        return $missing;
    }
}
