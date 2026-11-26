<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Inbound Shopify webhooks carry no app key. X-Shopify-Hmac-Sha256 is the base64 HMAC-SHA256 of
 * the raw body, keyed with the platform Shopify app's client secret. Fails closed: no secret, no
 * header or a wrong signature is a 401 before anything is read. Only a signed request resolves
 * the client, from X-Shopify-Shop-Domain.
 */
class VerifyShopifyWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::hasValidSignature($request)) {
            Log::warning('Shopify webhook rejected: missing or invalid signature', [
                'topic' => $request->header('X-Shopify-Topic'),
                'path' => $request->path(),
            ]);

            return response()->json(['ok' => false, 'error' => 'Invalid signature.'], 401);
        }

        $shop = strtolower(trim((string) $request->header('X-Shopify-Shop-Domain', '')));
        $tenant = preg_match('/\A[a-z0-9][a-z0-9-]*\.myshopify\.com\z/', $shop)
            ? Tenant::where('shopify_shop_domain', $shop)->where('status', 'active')->first()
            : null;

        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }

    public static function hasValidSignature(Request $request): bool
    {
        $secret = config('services.shopify.client_secret');
        $signature = $request->header('X-Shopify-Hmac-Sha256');

        if (! is_string($secret) || $secret === '' || ! is_string($signature) || $signature === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $request->getContent(), $secret, true));

        return hash_equals($expected, $signature);
    }
}
