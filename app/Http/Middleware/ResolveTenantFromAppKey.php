<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantFromAppKey
{
    /**
     * App keys are lowercase UUIDs. Only that form is looked up: MySQL compares app_key
     * ignoring case and treating fullwidth digits/letters as ASCII, so any other spelling
     * would reach the same client under a different rate-limit key.
     */
    public const KEY_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $appKey = $request->header('X-App-Key');

        if (! $appKey) {
            // No tenant header provided; continue without a tenant.
            $request->attributes->set('tenant', null);

            return $next($request);
        }

        $appKey = strtolower(trim($appKey));
        $tenant = preg_match(self::KEY_PATTERN, $appKey) ? Tenant::where('app_key', $appKey)->first() : null;

        if (! $tenant || $tenant->status !== 'active') {
            return response()->json([
                'ok' => false,
                'error' => 'Invalid or inactive tenant.',
            ], 404);
        }

        // Attach the resolved tenant to the request for downstream use.
        $request->attributes->set('tenant', $tenant);

        return $next($request);
    }
}
