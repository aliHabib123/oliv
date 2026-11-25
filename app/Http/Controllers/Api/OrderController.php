<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Commerce\CommercePayload;
use App\Http\Resources\Commerce\LegacyOrderStatusResource;
use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\IdCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use OpenApi\Attributes as OA;

class OrderController extends Controller
{
    public function __construct(
        private IdCodec $ids,
    ) {}

    #[OA\Get(
        path: '/v1/orders/{order_id}/status',
        tags: ['Orders'],
        summary: 'Get order status including fulfillment, financial, and tracking info',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(
        name: 'order_id',
        in: 'path',
        required: true,
        description: 'Order id as returned by the API, or the order number shoppers see (#1234 or 1234)',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Order status retrieved',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'order_id', type: 'string'),
                new OA\Property(property: 'order_name', type: 'string'),
                new OA\Property(property: 'financial_status', type: 'string', enum: ['pending', 'authorized', 'paid', 'partially_paid', 'partially_refunded', 'refunded', 'voided', 'expired', 'unknown']),
                new OA\Property(property: 'fulfillment_status', type: 'string', enum: ['unfulfilled', 'scheduled', 'on_hold', 'in_progress', 'partially_fulfilled', 'fulfilled', 'restocked', 'unknown']),
                new OA\Property(property: 'tracking_status', type: 'string', enum: ['order_placed', 'out_for_delivery', 'delivered']),
                new OA\Property(property: 'total', type: 'object', description: 'Decimal strings: subtotal, shipping, tax, total, plus currency'),
                new OA\Property(property: 'line_items', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'fulfillments', type: 'array', items: new OA\Items(type: 'object')),
                new OA\Property(property: 'data', ref: '#/components/schemas/CommerceOrder'),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Order not found')]
    public function status(Request $request, string $orderId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $provider = app(CommerceProvider::class);

        if (! $order = $this->findOrder($provider, $orderId)) {
            return response()->json(['ok' => false, 'error' => 'Order not found'], 404);
        }

        $status = LegacyOrderStatusResource::make($order, fn (string $id) => $this->ids->encode($provider->platform(), $id));

        // Tracking status override (for testing)
        if ($override = Cache::get($this->overrideKey($tenant, $order->id))) {
            $status['tracking_status'] = $override;
        }

        return response()->json([
            'ok' => true,
            ...$status,
            'data' => (new CommercePayload($this->ids, $provider->platform()))->make($order),
        ]);
    }

    /**
     * Override tracking status for testing purposes.
     */
    public function overrideTrackingStatus(Request $request, string $orderId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $validated = $request->validate([
            'tracking_status' => 'required|string|in:order_placed,out_for_delivery,delivered',
        ]);

        $provider = app(CommerceProvider::class);

        if (! $order = $this->findOrder($provider, $orderId)) {
            return response()->json(['ok' => false, 'error' => 'Order not found'], 404);
        }

        Cache::put($this->overrideKey($tenant, $order->id), $validated['tracking_status'], now()->addDays(7));

        return response()->json([
            'ok' => true,
            'order_id' => $this->ids->encode($provider->platform(), $order->id),
            'tracking_status' => $validated['tracking_status'],
            'message' => 'Tracking status override set (expires in 7 days)',
        ]);
    }

    /**
     * "#" followed by a plain order number, or a short number ("1142"), is searched as an
     * order number; anything else starting with "#" is rejected; the rest are order ids.
     */
    private function findOrder(CommerceProvider $provider, string $orderId): ?Order
    {
        if (str_starts_with($orderId, '#') || (ctype_digit($orderId) && strlen($orderId) <= 6)) {
            $number = substr($orderId, str_starts_with($orderId, '#') ? 1 : 0);

            if (! preg_match('/^[A-Za-z0-9-]{1,20}$/', $number)) {
                return null;
            }

            $id = $provider->findOrderId($number);

            return $id ? $provider->order($id) : null;
        }

        return $provider->order($this->ids->decode($provider->platform(), $orderId));
    }

    private function overrideKey(Tenant $tenant, string $orderId): string
    {
        return "tracking_status_override:{$tenant->id}:{$orderId}";
    }
}
