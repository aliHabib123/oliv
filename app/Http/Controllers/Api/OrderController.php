<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\Commerce\CommercePayload;
use App\Http\Resources\Commerce\LegacyOrderStatusResource;
use App\Models\ShopifyOrderMapping;
use App\Models\Tenant;
use App\Services\Checkout\GuestEmail;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\IdCodec;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use OpenApi\Attributes as OA;

class OrderController extends Controller
{
    public function __construct(
        private IdCodec $ids,
    ) {}

    /** Fewest digits a phone number may be matched on when the country code differs. */
    private const MIN_PHONE_DIGITS = 8;

    #[OA\Get(
        path: '/v1/orders/{order_id}/status',
        tags: ['Orders'],
        summary: 'Get order status including fulfillment, financial, and tracking info',
        description: 'The shopper proves the order is theirs with the phone number or email on it. A wrong phone or email gets the same 404 as an unknown order. Limited to 10 requests a minute per client and IP. After 20 wrong phone/email attempts on one order in an hour (from any IP), that order answers 429 until the hour is up.',
        security: [['AppKey' => []]]
    )]
    #[OA\Parameter(
        name: 'order_id',
        in: 'path',
        required: true,
        description: 'Order id as returned by the API, or the order number shoppers see (#1234 or 1234)',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Parameter(name: 'phone', in: 'query', required: false, description: 'Phone number on the order, any format (+971 50 123 4567, 0501234567). Phone or email is required.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'email', in: 'query', required: false, description: 'Email on the order, any case. Phone or email is required.', schema: new OA\Schema(type: 'string', format: 'email'))]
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
    #[OA\Response(response: 404, description: 'Order not found, or the phone or email does not match it')]
    #[OA\Response(response: 422, description: 'Error "contact_required": neither phone nor email was sent')]
    #[OA\Response(response: 429, description: 'Too many requests, or error "too_many_attempts": too many wrong phone/email attempts on this order (Retry-After header, seconds)')]
    public function status(Request $request, string $orderId): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        if (! $tenant) {
            return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
        }

        $phone = $request->query('phone');
        $email = $request->query('email');

        if (! (is_string($phone) && trim($phone) !== '') && ! (is_string($email) && trim($email) !== '')) {
            return response()->json(['ok' => false, 'error' => 'contact_required', 'message' => 'Send the phone number or email on the order.'], 422);
        }

        $provider = app(CommerceProvider::class);

        if (! $order = $this->findOrder($provider, $orderId)) {
            return response()->json(['ok' => false, 'error' => 'Order not found'], 404);
        }

        // Wrong contacts are counted on the order's own id, so "#1142", "1142" and the
        // order id share one count whatever IP they come from.
        $attempts = "order-status-contact:{$tenant->id}:".sha1($order->id);
        $maxAttempts = (int) config('commerce.rate_limits.order_status_failed_contacts', 20);

        if (RateLimiter::tooManyAttempts($attempts, $maxAttempts)) {
            return response()->json(['ok' => false, 'error' => 'too_many_attempts'], 429, ['Retry-After' => RateLimiter::availableIn($attempts)]);
        }

        // Same answer for "no such order" and "not your order", so neither can be told apart.
        if (! $this->contactMatches($tenant, $order, is_string($phone) ? $phone : null, is_string($email) ? $email : null)) {
            RateLimiter::hit($attempts, 3600);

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
     * Override tracking status for testing. Staff only: needs the server-to-server secret
     * in X-Staff-Secret; off when commerce.tracking_override_secret is unset. Not in the docs.
     */
    public function overrideTrackingStatus(Request $request, string $orderId): JsonResponse
    {
        $secret = config('commerce.tracking_override_secret');

        if (! is_string($secret) || $secret === '') {
            return response()->json(['ok' => false, 'error' => 'Not found'], 404);
        }

        if (! hash_equals($secret, (string) $request->header('X-Staff-Secret'))) {
            return response()->json(['ok' => false, 'error' => 'Forbidden'], 403);
        }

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

    private function contactMatches(Tenant $tenant, Order $order, ?string $phone, ?string $email): bool
    {
        // Guest orders carry a shared email (the client's contact or the global one), so it never
        // proves an order is yours: not for an order whose session had the email filled in by us
        // (whatever that address was), nor today's shared addresses on any other order.
        if ($email !== null && trim($email) !== '' && filled($order->email)
            && mb_strtolower(trim($email)) === mb_strtolower(trim($order->email))
            && ! in_array(mb_strtolower(trim($email)), GuestEmail::shared($tenant), true)
            && ! $this->placedWithGuestEmail($tenant, $order)) {
            return true;
        }

        if ($phone === null) {
            return false;
        }

        foreach ([$order->phone, $order->shippingAddress?->phone] as $onOrder) {
            if (is_string($onOrder) && $this->samePhone($phone, $onOrder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Digits only, leading zeros (00 international, 0 trunk prefix) dropped. Equal, or one
     * ends with the other when one has the country code ("0501234567" and "+971501234567").
     */
    private function samePhone(string $given, string $onOrder): bool
    {
        $a = ltrim(preg_replace('/\D/', '', $given), '0');
        $b = ltrim(preg_replace('/\D/', '', $onOrder), '0');

        if (strlen($a) < self::MIN_PHONE_DIGITS || strlen($b) < self::MIN_PHONE_DIGITS) {
            return false;
        }

        return $a === $b || str_ends_with($a, $b) || str_ends_with($b, $a);
    }

    private function placedWithGuestEmail(Tenant $tenant, Order $order): bool
    {
        return ShopifyOrderMapping::query()
            ->where('shopify_orders_mapping.tenant_id', $tenant->id)
            ->where('shopify_order_id', $order->id)
            ->join('checkout_sessions', 'checkout_sessions.id', '=', 'shopify_orders_mapping.checkout_session_id')
            ->where('checkout_sessions.customer_email_is_guest_fallback', true)
            ->exists();
    }

    private function overrideKey(Tenant $tenant, string $orderId): string
    {
        return "tracking_status_override:{$tenant->id}:{$orderId}";
    }
}
