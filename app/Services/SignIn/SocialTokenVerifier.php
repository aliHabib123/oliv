<?php

namespace App\Services\SignIn;

use App\Models\SignInSettings;
use App\Models\Tenant;
use App\Services\Commerce\Data\VerifiedEmail;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Push\Firebase\FirebaseFiles;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * Card 8.12 path 2: checks a Google or Apple ID token from the app on the server: signed by the
 * provider (its JWKS, RS256), issued by it, for this client's app (audience), not expired, for this
 * sign-in (nonce) and with a verified email.
 *
 * Audiences: Google, the client's iOS, Android and web client ids; Apple, the app's bundle id
 * (native iOS, from the iOS Firebase file) and the Services ID (Android, Apple's web sign-in).
 * Apple sends the SHA-256 of the app's raw nonce; Google sends the nonce as given.
 */
class SocialTokenVerifier
{
    public const GOOGLE = 'google';

    public const APPLE = 'apple';

    private const PROVIDERS = [
        self::GOOGLE => [
            'jwks' => 'https://www.googleapis.com/oauth2/v3/certs',
            'issuers' => ['https://accounts.google.com', 'accounts.google.com'],
        ],
        self::APPLE => [
            'jwks' => 'https://appleid.apple.com/auth/keys',
            'issuers' => ['https://appleid.apple.com'],
        ],
    ];

    private const JWKS_TTL = 3600;

    /** An unknown key id fetches the keys again at most this often, so bad tokens can't hammer the provider. */
    private const REFETCH_COOLDOWN = 60;

    /** Clock skew allowed on exp, iat and nbf, in seconds. */
    private const LEEWAY = 60;

    /**
     * @throws InvalidSocialTokenException when the token isn't one we accept
     * @throws UnverifiedEmailException when the provider didn't verify the email
     * @throws UnavailableException when the provider's keys can't be fetched
     */
    public function verify(Tenant $tenant, SignInSettings $settings, string $provider, string $idToken, ?string $nonce, ?string $firstName = null, ?string $lastName = null): VerifiedEmail
    {
        $claims = $this->claims($provider, $idToken);

        if (! in_array($claims['iss'] ?? null, self::PROVIDERS[$provider]['issuers'], true)) {
            throw new InvalidSocialTokenException('issuer');
        }

        if (array_intersect((array) ($claims['aud'] ?? []), $this->audiences($tenant, $settings, $provider)) === []) {
            throw new InvalidSocialTokenException('audience');
        }

        $expected = $nonce === null ? null : ($provider === self::APPLE ? hash('sha256', $nonce) : $nonce);

        if (($claims['nonce'] ?? null) !== $expected || ($provider === self::APPLE && $expected === null)) {
            throw new InvalidSocialTokenException('nonce');
        }

        $email = is_string($claims['email'] ?? null) ? mb_strtolower(trim($claims['email'])) : '';
        $verified = in_array($claims['email_verified'] ?? null, [true, 'true'], true);

        if ($email === '' || ! $verified) {
            throw new UnverifiedEmailException;
        }

        // Google puts the names in the token; Apple gives them to the app the first time only.
        return new VerifiedEmail(
            email: $email,
            firstName: self::name($claims['given_name'] ?? null) ?? self::name($firstName),
            lastName: self::name($claims['family_name'] ?? null) ?? self::name($lastName),
        );
    }

    /**
     * The audiences this client's app signs in with.
     *
     * @return list<string>
     */
    public function audiences(Tenant $tenant, SignInSettings $settings, string $provider): array
    {
        $audiences = $provider === self::GOOGLE
            ? [$settings->google_ios_client_id, $settings->google_android_client_id, $settings->google_web_client_id]
            : [$settings->apple_services_id, $this->bundleId($tenant)];

        return array_values(array_filter($audiences, fn ($audience) => is_string($audience) && $audience !== ''));
    }

    /**
     * The verified claims. A key id the cached key set doesn't know fetches it again (the provider
     * rotated its keys), at most once a minute.
     *
     * @return array<string, mixed>
     */
    private function claims(string $provider, string $idToken): array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;

        try {
            try {
                return (array) JWT::decode($idToken, JWK::parseKeySet($this->keys($provider)));
            } catch (UnexpectedValueException $exception) {
                if (! str_contains($exception->getMessage(), '"kid"') || ! Cache::add("sign-in:jwks:{$provider}:refetched", true, self::REFETCH_COOLDOWN)) {
                    throw $exception;
                }

                return (array) JWT::decode($idToken, JWK::parseKeySet($this->keys($provider, fresh: true)));
            }
        } catch (UnavailableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidSocialTokenException('signature', $exception);
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    /**
     * The provider's public keys: the same for every client (no client data), so one cache entry each.
     *
     * @return array{keys: list<array<string, mixed>>}
     */
    private function keys(string $provider, bool $fresh = false): array
    {
        $key = "sign-in:jwks:{$provider}";

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::JWKS_TTL, function () use ($provider): array {
            try {
                $response = Http::acceptJson()->timeout(10)->get(self::PROVIDERS[$provider]['jwks']);
            } catch (Throwable $exception) {
                throw new UnavailableException("The {$provider} sign-in keys could not be fetched.", 0, $exception);
            }

            if (! $response->successful() || ! is_array($response->json('keys'))) {
                Log::warning('Sign-in keys not fetched', ['provider' => $provider, 'status' => $response->status()]);

                throw new UnavailableException("The {$provider} sign-in keys could not be fetched.");
            }

            return ['keys' => $response->json('keys')];
        });
    }

    /** The iOS app's bundle id, from the GoogleService-Info.plist staff saved (card 3.20). */
    private function bundleId(Tenant $tenant): ?string
    {
        if (blank($tenant->firebase_ios_config)) {
            return null;
        }

        try {
            return FirebaseFiles::ios($tenant->firebase_ios_config)['bundle_id'];
        } catch (Throwable) {
            return null;
        }
    }

    private static function name(mixed $name): ?string
    {
        $name = is_string($name) ? trim($name) : '';

        return $name === '' ? null : mb_substr($name, 0, 255);
    }
}
