<?php

namespace App\Services\Shopify;

use App\Models\Tenant;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Support\StoreTimeout;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ShopifyStorefrontService
{
    /**
     * Shopify Storefront API version to use.
     */
    private const API_VERSION = '2025-10';

    /**
     * Execute a GraphQL query against the tenant's Storefront API, throwing on failure.
     *
     * @return array<string, mixed>
     *
     * @throws CommerceException
     */
    public function query(Tenant $tenant, string $query, array $variables = [], ?string $customerToken = null): array
    {
        $domain = $tenant->shopify_shop_domain;
        $token = $tenant->shopify_storefront_token;

        if (! $domain || ! $token) {
            Log::warning('ShopifyStorefrontService: missing domain or token for tenant', [
                'tenant_id' => $tenant->id ?? null,
            ]);

            throw new UnauthorizedException('Missing Shopify domain or storefront token.');
        }

        $endpoint = sprintf('https://%s/api/%s/graphql.json', $domain, self::API_VERSION);

        $headers = [
            'X-Shopify-Storefront-Access-Token' => $token,
            'Content-Type' => 'application/json',
        ];

        if ($customerToken) {
            $headers['X-Shopify-Customer-Access-Token'] = $customerToken;
        }

        try {
            $response = Http::withHeaders($headers)
                ->timeout(StoreTimeout::seconds(30))
                ->post($endpoint, [
                    'query' => $query,
                    'variables' => $variables,
                ]);
        } catch (\Throwable $exception) {
            Log::error('ShopifyStorefrontService: HTTP error when calling Storefront API', [
                'tenant_id' => $tenant->id ?? null,
                'exception' => $exception,
            ]);

            throw new UnavailableException('Storefront API unreachable.', 0, $exception);
        }

        if (! $response->ok()) {
            Log::warning('ShopifyStorefrontService: non-OK response from Storefront API', [
                'tenant_id' => $tenant->id ?? null,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            throw match ($response->status()) {
                401, 403 => new UnauthorizedException('Storefront API rejected the token.'),
                429 => new RateLimitedException('Storefront API rate limit reached.'),
                default => new UnavailableException('Storefront API returned '.$response->status().'.'),
            };
        }

        $json = $response->json();

        if (! empty($json['errors'])) {
            Log::warning('ShopifyStorefrontService: GraphQL errors returned', [
                'tenant_id' => $tenant->id ?? null,
                'errors' => $json['errors'],
            ]);

            if (collect($json['errors'])->contains(fn ($error) => Arr::get($error, 'extensions.code') === 'THROTTLED')) {
                throw new RateLimitedException('Storefront API rate limit reached.');
            }

            throw new CommerceException('Storefront API returned GraphQL errors.');
        }

        return $json['data'] ?? [];
    }
}
