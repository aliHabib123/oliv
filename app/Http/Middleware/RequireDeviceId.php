<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Carts and checkout are keyed by the shopper's device (card S1): without X-Device-ID every
 * such shopper of a client would share one cart. The id is the app's own random id (a UUID).
 * Requests without a client are left to the controller's "Tenant not found".
 */
class RequireDeviceId
{
    public const PATTERN = '/^[A-Za-z0-9._:-]{8,255}$/';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('tenant')) {
            return $next($request);
        }

        $deviceId = $request->header('X-Device-ID');

        if (! is_string($deviceId) || ! preg_match(self::PATTERN, $deviceId)) {
            return response()->json([
                'ok' => false,
                'error' => 'device_id_required',
                'message' => 'Send the X-Device-ID header: the app\'s device id, 8 to 255 letters, digits or . _ : -',
            ], 422);
        }

        return $next($request);
    }
}
