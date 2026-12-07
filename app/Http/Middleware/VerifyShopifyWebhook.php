<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inbound Shopify webhooks carry no app key. X-Shopify-Hmac-Sha256 is the base64 HMAC-SHA256 of
 * the raw body, keyed with the client secret of the Shopify app that sent it. Fails closed: no
 * secret, no header or a wrong signature is a 401 before anything is read.
 *
 * Which clients a signed request is for depends on the secret that signed it (card 3.14 QA): a
 * client with its own custom app secret only accepts requests signed with that secret, and the
 * platform app's secret only speaks for clients on the shop that have none. So a client can't
 * reach another client on the same shop domain by signing with its own secret. `tenant` is the
 * one of those clients whose app is served (liveClient()), `shopify_tenants` all of them whatever
 * their status (compliance webhooks handle suspended clients' shopper data too).
 */
class VerifyShopifyWebhook
{
    public const PLATFORM_SECRET = 'platform';

    public function handle(Request $request, Closure $next): Response
    {
        $shop = self::shopDomain($request);
        $tenants = $shop ? Tenant::where('shopify_shop_domain', $shop)->orderBy('id')->get() : new Collection;

        $signers = self::signers($request, $tenants);

        if ($signers === null) {
            Log::warning('Shopify webhook rejected: missing or invalid signature', [
                'topic' => $request->header('X-Shopify-Topic'),
                'path' => $request->path(),
            ]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature.'], 401);
        }

        $request->attributes->set('tenant', self::liveClient($signers));
        $request->attributes->set('shopify_tenants', $signers);

        return $next($request);
    }

    /**
     * Card 6.9: the client whose app the shop serves. An active client first (the oldest), else a
     * past-due client still in its billing grace (Tenant::servesApp()), the most recent to fall
     * past due first; null when none.
     */
    public static function liveClient(Collection $signers): ?Tenant
    {
        return $signers->sortBy('id')->firstWhere('status', 'active')
            ?? $signers->filter(fn (Tenant $tenant): bool => $tenant->servesApp())
                ->sortBy([['past_due_since', 'desc'], ['id', 'asc']])
                ->first();
    }

    /**
     * The clients on the shop the signature speaks for, or null when no known secret signed it.
     */
    public static function signers(Request $request, Collection $tenants): ?Collection
    {
        $matched = self::hasValidSignature($request, $tenants->pluck('shopify_client_secret', 'id')->all());

        if ($matched === null) {
            return null;
        }

        return $tenants->filter(fn (Tenant $tenant) => filled($tenant->shopify_client_secret)
            ? $matched === (string) $tenant->id
            : $matched === self::PLATFORM_SECRET)->values();
    }

    /**
     * Which secret signed the request: a client id (its own app's secret), PLATFORM_SECRET, or null.
     *
     * @param  array<int|string, string|null>  $clientSecrets  client id => that client's app secret
     */
    public static function hasValidSignature(Request $request, array $clientSecrets = []): ?string
    {
        $signature = $request->header('X-Shopify-Hmac-Sha256');

        if (! is_string($signature) || $signature === '') {
            return null;
        }

        $matches = fn (mixed $secret) => is_string($secret) && $secret !== ''
            && hash_equals(base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true)), $signature);

        foreach ($clientSecrets as $tenantId => $secret) {
            if ($matches($secret)) {
                return (string) $tenantId;
            }
        }

        return $matches(config('services.shopify.client_secret')) ? self::PLATFORM_SECRET : null;
    }

    private static function shopDomain(Request $request): ?string
    {
        $shop = strtolower(trim((string) $request->header('X-Shopify-Shop-Domain', '')));

        return preg_match('/\A[a-z0-9][a-z0-9-]*\.myshopify\.com\z/', $shop) ? $shop : null;
    }
}
