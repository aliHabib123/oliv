<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCustomerToken;
use App\Models\DeviceToken;
use App\Services\Commerce\Data\CommerceContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class DeviceTokenController extends Controller
{
    #[OA\Post(
        path: '/v1/device-tokens/register',
        tags: ['Device Tokens'],
        summary: 'Register device push token (FCM registration token)',
        description: 'Send X-Customer-Token when the shopper is signed in: the device is then linked to that shopper and gets pushes sent to them. Without it, or with a token that is no longer valid, registration still succeeds but never changes an existing link: only the linked shopper\'s own sign-out, password change or account deletion unlinks a device, and another shopper\'s valid token relinks it. A new device is registered as a guest. Re-register after sign-in and sign-out. See contracts/devices/v1.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(name: 'X-Customer-Token', in: 'header', required: false, description: 'The signed-in shopper\'s token; links the device to them. Missing or invalid: the device\'s link is left as it is (a new device is a guest).', schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['push_token'],
            properties: [
                new OA\Property(property: 'push_token', type: 'string', description: 'The Firebase Cloud Messaging registration token of this app install'),
                new OA\Property(property: 'provider', type: 'string', enum: ['firebase'], nullable: true, description: 'Optional; firebase is the only provider'),
                new OA\Property(property: 'device_type', type: 'string', nullable: true),
                new OA\Property(property: 'platform', type: 'string', enum: ['ios', 'android'], nullable: true),
                new OA\Property(property: 'app_version', type: 'string', nullable: true),
                new OA\Property(property: 'language', type: 'string', nullable: true, example: 'en', description: 'The language the app shows the shopper (a code from GET /v1/catalog/languages, e.g. en, ar, pt-BR); used for pushes sent by language. Leaving it out keeps the last one sent.'),
                new OA\Property(property: 'country', type: 'string', nullable: true, example: 'AE', description: 'Card 9.3: the shopper\'s country in the app (ISO 3166-1 alpha-2, a code from GET /v1/catalog/countries; the X-Country the app sends); used for pushes sent by country. Leaving it out keeps the last one sent; a device that never sent one counts as the client\'s default country.'),
                new OA\Property(property: 'metadata', type: 'object', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 201, description: 'Device token registered; data.customer_linked is true when this request\'s X-Customer-Token linked it to that shopper')]
    #[OA\Response(response: 400, description: 'Tenant not found')]
    #[OA\Response(response: 422, description: 'Validation failed')]
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'push_token' => 'required|string',
            'provider' => 'nullable|string|in:'.DeviceToken::PROVIDER_FIREBASE,
            'device_type' => 'nullable|string',
            'platform' => 'nullable|string|in:ios,android',
            'app_version' => 'nullable|string',
            'language' => ['nullable', 'string', 'max:16', 'regex:/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})?$/'],
            'country' => ['nullable', 'string', fn (string $attribute, mixed $value, \Closure $fail) => is_string($value) && CommerceContext::isCountry(strtoupper($value)) ? null : $fail('The country must be an ISO 3166-1 alpha-2 code, e.g. AE.')],
            'metadata' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $tenant = $request->attributes->get('tenant');

            if (! $tenant) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant not found',
                ], 400);
            }

            $customerToken = $request->attributes->get(ResolveCustomerToken::ATTRIBUTE);

            $deviceToken = DeviceToken::registerToken(
                tenantId: $tenant->id,
                pushToken: $request->push_token,
                provider: DeviceToken::PROVIDER_FIREBASE,
                deviceType: $request->device_type,
                platform: $request->platform,
                appVersion: $request->app_version,
                metadata: $request->metadata,
                customerToken: $customerToken,
                language: $request->input('language'),
                country: is_string($request->input('country')) ? strtoupper($request->input('country')) : null,
            );

            return response()->json([
                'success' => true,
                'message' => 'Device token registered successfully',
                'data' => [
                    'id' => $deviceToken->id,
                    'push_token' => $deviceToken->push_token,
                    'provider' => $deviceToken->provider,
                    'customer_linked' => $customerToken !== null && $deviceToken->customer_id === $customerToken->customer_id,
                    'registered_at' => $deviceToken->created_at,
                ],
            ], 201);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to register device token',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    #[OA\Post(
        path: '/v1/device-tokens/unregister',
        tags: ['Device Tokens'],
        summary: 'Unregister device push token',
        description: 'A device linked to a signed-in shopper (an active session) can only be unregistered with that shopper\'s X-Customer-Token.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(name: 'X-Customer-Token', in: 'header', required: false, description: 'Needed when the device is linked to a signed-in shopper: that shopper\'s token.', schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['push_token'],
            properties: [
                new OA\Property(property: 'push_token', type: 'string'),
            ]
        )
    )]
    #[OA\Response(response: 200, description: 'Device token unregistered')]
    #[OA\Response(response: 400, description: 'Tenant not found')]
    #[OA\Response(response: 403, description: 'The device is linked to a signed-in shopper and the request has no X-Customer-Token of theirs')]
    #[OA\Response(response: 422, description: 'Validation failed')]
    public function unregister(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'push_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $tenant = $request->attributes->get('tenant');

            if (! $tenant) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tenant not found',
                ], 400);
            }

            $device = DeviceToken::where('tenant_id', $tenant->id)
                ->where('push_token', $request->push_token)
                ->first();

            if ($device?->isLinkedToActiveSession()
                && $request->attributes->get(ResolveCustomerToken::ATTRIBUTE)?->customer_id !== $device->customer_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This device is signed in to a customer account; send that customer\'s X-Customer-Token to unregister it',
                ], 403);
            }

            $device?->delete();

            return response()->json([
                'success' => true,
                'message' => $device ? 'Device token unregistered successfully' : 'Device token not found',
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to unregister device token',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
