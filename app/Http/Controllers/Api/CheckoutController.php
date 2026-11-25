<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CheckoutEvent;
use App\Services\Cart\CartService;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * Legacy web checkout (the store's hosted checkout page); the app uses native checkout
 * (CheckoutSessionController). Kept until backlog B5.
 */
class CheckoutController extends Controller
{
    public function __construct(
        private CartService $cartService,
    ) {}

    #[OA\Post(
        path: '/v1/checkout/create',
        tags: ['Checkout'],
        summary: 'Create a checkout hosted by the store (legacy web checkout)',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceDeviceId')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCustomerToken')]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            required: ['line_items'],
            properties: [
                new OA\Property(
                    property: 'line_items',
                    type: 'array',
                    items: new OA\Items(
                        required: ['variant_id', 'quantity'],
                        properties: [
                            new OA\Property(property: 'variant_id', type: 'string'),
                            new OA\Property(property: 'quantity', type: 'integer', minimum: 1),
                        ]
                    )
                ),
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: 'Checkout created successfully',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'checkout_id', type: 'string'),
                new OA\Property(property: 'checkout_url', type: 'string'),
                new OA\Property(property: 'is_authenticated', type: 'boolean'),
            ]
        )
    )]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function create(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'line_items' => 'required|array',
                'line_items.*.variant_id' => 'required|string',
                'line_items.*.quantity' => 'required|integer|min:1',
            ]);

            $tenant = $request->attributes->get('tenant');

            $customerInfo = $this->cartService->customerInfoFromRequest($request);

            // Get local cart model (for database ID)
            $localCart = $this->cartService->findCartModel($tenant, $customerInfo);

            $checkout = app(CommerceProvider::class)->webCheckout(
                array_map(fn (array $item) => new CartLineInput($item['variant_id'], (int) $item['quantity']), $validated['line_items']),
                $customerInfo['shopify_token'],
            );

            // Log checkout creation
            CheckoutEvent::create([
                'tenant_id' => $tenant->id,
                'cart_id' => $localCart?->id,
                'shopify_customer_id' => $customerInfo['shopify_customer_id'],
                'customer_email' => $customerInfo['customer_email'],
                'device_id' => $customerInfo['device_id'],
                'checkout_id' => $checkout->id,
                'checkout_url' => $checkout->url,
                'event_type' => 'checkout_created',
                'line_items' => $validated['line_items'],
                'subtotal_price' => $this->price($checkout->subtotal),
                'total_price' => $this->price($checkout->total),
            ]);

            return response()->json([
                'ok' => true,
                'checkout_id' => $checkout->id,
                'checkout_url' => $checkout->url,
                'is_authenticated' => ! empty($customerInfo['shopify_token']),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    private function price(?Money $money): ?float
    {
        return $money ? (float) $money->toDecimal() : null;
    }
}
