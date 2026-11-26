<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCustomerToken;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use OpenApi\Attributes as OA;

class DeviceTokenController extends Controller
{
    #[OA\Post(
        path: '/v1/device-tokens/register',
        tags: ['Device Tokens'],
        summary: 'Register device push token',
        description: 'Send X-Customer-Token when the shopper is signed in: the device then gets pushes sent to that shopper. Without it, or with a token that is no longer valid, the device is registered as a guest (unlinked); registration never fails on the token. Re-register after sign-in and sign-out. See contracts/devices/v1.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(name: 'X-Customer-Token', in: 'header', required: false, description: 'The signed-in shopper\'s token; links the device to them. Missing or invalid: registered unlinked.', schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['push_token'],
            properties: [
                new OA\Property(property: 'push_token', type: 'string'),
                new OA\Property(property: 'provider', type: 'string', enum: ['onesignal', 'firebase'], nullable: true),
                new OA\Property(property: 'device_type', type: 'string', nullable: true),
                new OA\Property(property: 'platform', type: 'string', enum: ['ios', 'android'], nullable: true),
                new OA\Property(property: 'app_version', type: 'string', nullable: true),
                new OA\Property(property: 'metadata', type: 'object', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 201, description: 'Device token registered; data.customer_linked tells whether it is linked to the signed-in shopper')]
    #[OA\Response(response: 400, description: 'Tenant not found')]
    #[OA\Response(response: 422, description: 'Validation failed')]
    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'push_token' => 'required|string',
            'provider' => 'nullable|string|in:onesignal,firebase',
            'device_type' => 'nullable|string',
            'platform' => 'nullable|string|in:ios,android',
            'app_version' => 'nullable|string',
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

            $deviceToken = DeviceToken::registerToken(
                tenantId: $tenant->id,
                pushToken: $request->push_token,
                provider: $request->provider ?? 'onesignal',
                deviceType: $request->device_type,
                platform: $request->platform,
                appVersion: $request->app_version,
                metadata: $request->metadata,
                customerToken: $request->attributes->get(ResolveCustomerToken::ATTRIBUTE)
            );

            return response()->json([
                'success' => true,
                'message' => 'Device token registered successfully',
                'data' => [
                    'id' => $deviceToken->id,
                    'push_token' => $deviceToken->push_token,
                    'provider' => $deviceToken->provider,
                    'customer_linked' => $deviceToken->customer_id !== null,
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
        security: [['XAppKey' => []]]
    )]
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

            $deleted = DeviceToken::where('tenant_id', $tenant->id)
                ->where('push_token', $request->push_token)
                ->delete();

            return response()->json([
                'success' => true,
                'message' => $deleted ? 'Device token unregistered successfully' : 'Device token not found',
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
