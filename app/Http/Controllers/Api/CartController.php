<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Commerce\CommercePayload;
use App\Http\Resources\Commerce\LegacyCartResource;
use App\Services\Cart\CartService;
use App\Services\Commerce\Data\Cart;
use App\Services\Commerce\IdCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * `cart` keeps the pre-2.1 Shopify-shaped payload for current app builds;
 * `data` is the platform-neutral Cart.
 */
class CartController extends Controller
{
    public function __construct(
        private CartService $cartService,
        private IdCodec $ids,
    ) {}

    #[OA\Post(
        path: '/v1/cart/add',
        tags: ['Cart'],
        summary: 'Add item to cart',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['product_id', 'variant_id'],
            properties: [
                new OA\Property(property: 'product_id', type: 'string'),
                new OA\Property(property: 'variant_id', type: 'string'),
                new OA\Property(property: 'quantity', type: 'integer', minimum: 1, default: 1),
                new OA\Property(property: 'attributes', type: 'object', nullable: true),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Item added to cart',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'cart', type: 'object', nullable: true, description: 'Legacy cart shape (lines.edges[].node), kept for current app builds'),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceCart', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function add(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'product_id' => 'required|string',
                'variant_id' => 'required|string',
                'quantity' => 'integer|min:1',
                'attributes' => 'array',
            ]);

            $tenant = $request->attributes->get('tenant');
            if (! $tenant) {
                return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
            }

            $customerInfo = $this->cartService->customerInfoFromRequest($request);

            $cart = $this->cartService->addToCart(
                tenant: $tenant,
                customerInfo: $customerInfo,
                productId: $this->ids->decode($tenant->commercePlatform(), $validated['product_id']),
                variantId: $this->ids->decode($tenant->commercePlatform(), $validated['variant_id']),
                quantity: $validated['quantity'] ?? 1,
                attributes: $validated['attributes'] ?? null
            );

            return $this->respond($tenant->commercePlatform(), $cart);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    #[OA\Post(
        path: '/v1/cart/remove',
        tags: ['Cart'],
        summary: 'Remove item from cart',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['line_id'],
            properties: [
                new OA\Property(property: 'line_id', type: 'string'),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Item removed from cart',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'cart', type: 'object', nullable: true, description: 'Legacy cart shape (lines.edges[].node), kept for current app builds'),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceCart', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function remove(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'line_id' => 'required|string',
            ]);

            $tenant = $request->attributes->get('tenant');
            if (! $tenant) {
                return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
            }

            $customerInfo = $this->cartService->customerInfoFromRequest($request);

            $cart = $this->cartService->removeFromCart(
                tenant: $tenant,
                customerInfo: $customerInfo,
                lineId: $this->ids->decode($tenant->commercePlatform(), $validated['line_id'])
            );

            return $this->respond($tenant->commercePlatform(), $cart);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    #[OA\Post(
        path: '/v1/cart/update',
        tags: ['Cart'],
        summary: 'Update cart item quantity',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['line_id', 'quantity'],
            properties: [
                new OA\Property(property: 'line_id', type: 'string'),
                new OA\Property(property: 'quantity', type: 'integer', minimum: 0),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Cart item updated',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'cart', type: 'object', nullable: true, description: 'Legacy cart shape (lines.edges[].node), kept for current app builds'),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceCart', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function update(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'line_id' => 'required|string',
                'quantity' => 'required|integer|min:0',
            ]);

            $tenant = $request->attributes->get('tenant');
            if (! $tenant) {
                return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
            }

            $customerInfo = $this->cartService->customerInfoFromRequest($request);

            $cart = $this->cartService->updateCartLine(
                tenant: $tenant,
                customerInfo: $customerInfo,
                lineId: $this->ids->decode($tenant->commercePlatform(), $validated['line_id']),
                quantity: $validated['quantity']
            );

            return $this->respond($tenant->commercePlatform(), $cart);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    #[OA\Get(
        path: '/v1/cart',
        tags: ['Cart'],
        summary: 'Get current cart',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\Response(
        response: 200,
        description: 'Current cart data',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'cart', type: 'object', nullable: true, description: 'Legacy cart shape (lines.edges[].node), kept for current app builds'),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceCart', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function get(Request $request): JsonResponse
    {
        try {
            $tenant = $request->attributes->get('tenant');
            if (! $tenant) {
                return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
            }

            $customerInfo = $this->cartService->customerInfoFromRequest($request);

            $cart = $this->cartService->getCart(
                tenant: $tenant,
                customerInfo: $customerInfo
            );

            return $this->respond($tenant->commercePlatform(), $cart);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    #[OA\Post(
        path: '/v1/cart/clear',
        tags: ['Cart'],
        summary: 'Remove every item from the current cart',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\Response(
        response: 200,
        description: 'Cart cleared (cart is null when the shopper has none)',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'cart', type: 'object', nullable: true, description: 'Legacy cart shape (lines.edges[].node), kept for current app builds'),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceCart', nullable: true),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function clear(Request $request): JsonResponse
    {
        try {
            $tenant = $request->attributes->get('tenant');
            if (! $tenant) {
                return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
            }

            $cart = $this->cartService->clearCart($tenant, $this->cartService->customerInfoFromRequest($request));

            return $this->respond($tenant->commercePlatform(), $cart);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    private function respond(string $platform, ?Cart $cart): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'cart' => LegacyCartResource::make($cart),
            'data' => (new CommercePayload($this->ids, $platform))->make($cart),
        ]);
    }
}
