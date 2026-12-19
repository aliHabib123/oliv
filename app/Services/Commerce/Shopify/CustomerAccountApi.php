<?php

namespace App\Services\Commerce\Shopify;

use App\Models\Tenant;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Commerce\Exceptions\UnsupportedFeatureException;
use App\Support\StoreTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Card 8.12 path 1: Shopify's Customer Account API for stores on new customer accounts. The app
 * runs the sign-in page (OAuth 2.0 code flow with PKCE, a public client from the store's Headless
 * channel); this server swaps the code for tokens, refreshes them and signs the shopper out, so
 * the tokens never reach the app. https://shopify.dev/docs/api/customer
 *
 * Endpoints come from the store's discovery documents, cached per client.
 */
class CustomerAccountApi
{
    public const SCOPE = 'openid email customer-account-api:full';

    private const DISCOVERY_TTL = 86400;

    /**
     * @return array{authorization_endpoint: string, token_endpoint: string, end_session_endpoint: ?string, graphql_api: string}
     *
     * @throws UnsupportedFeatureException when the store has no customer accounts sign-in
     * @throws UnavailableException
     */
    public function endpoints(Tenant $tenant): array
    {
        return Cache::remember("commerce:{$tenant->id}:customer-accounts:endpoints", self::DISCOVERY_TTL, function () use ($tenant): array {
            $base = 'https://'.$tenant->shopify_shop_domain;
            $openId = $this->discover("{$base}/.well-known/openid-configuration");
            $api = $this->discover("{$base}/.well-known/customer-account-api");

            foreach (['authorization_endpoint', 'token_endpoint'] as $key) {
                if (! is_string($openId[$key] ?? null) || ! str_starts_with($openId[$key], 'https://')) {
                    throw new UnsupportedFeatureException('The store has no customer accounts sign-in.');
                }
            }

            if (! is_string($api['graphql_api'] ?? null) || ! str_starts_with($api['graphql_api'], 'https://')) {
                throw new UnsupportedFeatureException('The store has no Customer Account API.');
            }

            return [
                'authorization_endpoint' => $openId['authorization_endpoint'],
                'token_endpoint' => $openId['token_endpoint'],
                'end_session_endpoint' => is_string($openId['end_session_endpoint'] ?? null) ? $openId['end_session_endpoint'] : null,
                'graphql_api' => $api['graphql_api'],
            ];
        });
    }

    /**
     * The tokens for a code from the sign-in page, or null when Shopify refuses the code.
     *
     * @return array{access_token: string, refresh_token: ?string, id_token: ?string, expires_in: int}|null
     */
    public function exchangeCode(Tenant $tenant, string $clientId, string $code, string $codeVerifier, string $redirectUri): ?array
    {
        return $this->token($tenant, [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code' => $code,
            'code_verifier' => $codeVerifier,
        ]);
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, id_token: ?string, expires_in: int}|null
     */
    public function refresh(Tenant $tenant, string $clientId, string $refreshToken): ?array
    {
        return $this->token($tenant, [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ]);
    }

    /**
     * Mobile clients call the logout endpoint as an API (200 when done). An unknown session is not an error.
     */
    public function logOut(Tenant $tenant, string $idToken): void
    {
        $endpoint = $this->endpoints($tenant)['end_session_endpoint'];

        if ($endpoint === null) {
            return;
        }

        $response = $this->send(fn () => $this->http()->get($endpoint, ['id_token_hint' => $idToken]));

        if ($response->serverError()) {
            throw new UnavailableException('The store could not sign the shopper out.');
        }
    }

    /**
     * The signed-in customer's id (same GID as in the Admin API), or null when Shopify no longer
     * accepts the token.
     */
    public function customerId(Tenant $tenant, string $accessToken): ?string
    {
        return $this->customer($tenant, $accessToken)['id'] ?? null;
    }

    /**
     * The signed-in customer's id and when their account was created, or null when Shopify no
     * longer accepts the token.
     *
     * @return array{id: string, created_at: ?CarbonImmutable}|null
     */
    public function customer(Tenant $tenant, string $accessToken): ?array
    {
        $endpoint = $this->endpoints($tenant)['graphql_api'];
        $response = $this->send(fn () => $this->http()
            ->withHeaders(['Authorization' => $accessToken])
            ->post($endpoint, ['query' => 'query CustomerId { customer { id creationDate } }', 'variables' => (object) []]));

        if (in_array($response->status(), [401, 403], true)) {
            return null;
        }

        if (! $response->successful()) {
            throw new UnavailableException('The Customer Account API did not answer.');
        }

        $id = $response->json('data.customer.id');
        $created = $response->json('data.customer.creationDate');

        return is_string($id) && $id !== '' ? [
            'id' => $id,
            'created_at' => is_string($created) ? CarbonImmutable::parse($created) : null,
        ] : null;
    }

    /**
     * The claims of an ID token received straight from the token endpoint over TLS, which OpenID
     * Connect lets a client trust without checking its signature (Core 1.0, 3.1.3.7).
     *
     * @return array<string, mixed>
     */
    public static function idTokenClaims(?string $idToken): array
    {
        $parts = explode('.', (string) $idToken);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) : null;

        return is_array($claims) ? $claims : [];
    }

    /**
     * @return array{access_token: string, refresh_token: ?string, id_token: ?string, expires_in: int}|null
     */
    private function token(Tenant $tenant, array $form): ?array
    {
        $endpoint = $this->endpoints($tenant)['token_endpoint'];
        $response = $this->send(fn () => $this->http()->asForm()->post($endpoint, $form));

        if ($response->clientError()) {
            Log::info('Customer Account API refused a token request', [
                'tenant_id' => $tenant->id,
                'grant' => $form['grant_type'],
                'status' => $response->status(),
                'error' => is_string($response->json('error')) ? $response->json('error') : null,
            ]);

            return null;
        }

        $access = $response->json('access_token');

        if (! $response->successful() || ! is_string($access) || $access === '') {
            throw new UnavailableException('The store could not sign the shopper in.');
        }

        return [
            'access_token' => $access,
            'refresh_token' => is_string($response->json('refresh_token')) ? $response->json('refresh_token') : null,
            'id_token' => is_string($response->json('id_token')) ? $response->json('id_token') : null,
            'expires_in' => max(60, (int) $response->json('expires_in', 3600)),
        ];
    }

    /** @return array<string, mixed> */
    private function discover(string $url): array
    {
        $response = $this->send(fn () => $this->http()->get($url));

        if ($response->status() === 404) {
            throw new UnsupportedFeatureException('The store has no customer accounts sign-in.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new UnavailableException('The store did not answer the sign-in discovery.');
        }

        return $response->json();
    }

    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException $exception) {
            throw new UnavailableException('The store could not be reached.', 0, $exception);
        }
    }

    /** Shopify answers requests without a User-Agent with 403. */
    private function http(): PendingRequest
    {
        return Http::acceptJson()->withUserAgent('YottoCode/1.0')->timeout(StoreTimeout::seconds(15));
    }
}
