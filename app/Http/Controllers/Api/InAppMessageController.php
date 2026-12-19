<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Middleware\ResolveCustomerToken;
use App\Services\InAppMessages\InAppMessageFeed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class InAppMessageController extends Controller
{
    #[OA\Get(
        path: '/v1/in-app-messages',
        tags: ['Content'],
        summary: 'In-app messages this shopper should see now (contracts/in-app-messages/v1)',
        description: 'Turned on, inside their dates and for this shopper: X-Customer-Token decides signed in or not (an invalid token counts as not signed in), Accept-Language picks the language among the client\'s (else their default). Card 9.3: messages the client limited to other countries are left out (X-Country or country, resolved as on /v1/home). Newest first.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'X-Customer-Token', in: 'header', required: false, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'Accept-Language', in: 'header', required: false, schema: new OA\Schema(type: 'string', example: 'ar'))]
    #[OA\Response(response: 200, description: '{version: 1, messages: [...]}')]
    #[OA\Response(response: 404, description: 'Unknown app key')]
    public function index(Request $request, InAppMessageFeed $feed): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');

        if (! $tenant) {
            return response()->json(['success' => false, 'message' => 'Tenant not found'], 400);
        }

        return response()->json($feed->for(
            $tenant,
            $request->attributes->get(ResolveCustomerToken::ATTRIBUTE) !== null,
            $request->header('Accept-Language'),
            now(),
            $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->country,
        ));
    }
}
