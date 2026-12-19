<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PaymentUnverifiedException;
use App\Exceptions\PspApiException;
use App\Models\CheckoutSession;
use App\Models\PaymentGateway;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CartLineInput;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class TamaraService
{
    /** Tamara checkout page language per shopper language; English otherwise. */
    private const LOCALES = ['en' => 'en_US', 'ar' => 'ar_SA'];

    public function __construct(
        private CommerceManager $commerce,
        private CheckoutSessionService $sessions,
    ) {}

    /**
     * Create a Tamara checkout for the session with the client's server-side token. The amount is
     * the session's. Never logs the token, the consumer or Tamara's error body.
     *
     * @return array{order_id: string, checkout_url: string, psp_session_data: array}
     *
     * @throws PspApiException
     */
    public function initializePayment(CheckoutSession $session, PaymentGateway $gateway, ?string $language = null): array
    {
        $config = $gateway->getServerConfig();
        $apiToken = $config['api_token'] ?? null;

        if (! $apiToken) {
            throw new PspApiException('tamara', 'Missing api_token in gateway config');
        }

        $baseUrl = PaymentGatewayType::TAMARA->getApiUrl($gateway->is_test_mode);
        $payload = $this->buildCreateOrderPayload($session, $language);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$apiToken}",
                'Content-Type' => 'application/json',
            ])
                ->timeout(30)
                ->post("{$baseUrl}/checkout", $payload);
        } catch (\Throwable $e) {
            Log::error('Tamara API connection error', [
                'session_uuid' => $session->session_uuid,
                'error' => $e->getMessage(),
            ]);
            throw new PspApiException('tamara', 'Connection error: '.$e->getMessage(), null, 0, $e);
        }

        if (! $response->successful()) {
            $errorCodes = $this->errorCodes($response->json());
            Log::error('Tamara API error response', [
                'session_uuid' => $session->session_uuid,
                'status' => $response->status(),
                'error_codes' => $errorCodes,
            ]);
            throw new PspApiException('tamara', 'API returned '.$response->status(), ['error_codes' => $errorCodes], $response->status());
        }

        $data = $response->json();
        $orderId = $data['order_id'] ?? null;
        $checkoutUrl = $data['checkout_url'] ?? null;

        if (! $orderId || ! $checkoutUrl) {
            throw new PspApiException('tamara', 'Missing order_id or checkout_url in response', Arr::only((array) $data, ['status']));
        }

        return [
            'order_id' => $orderId,
            'checkout_url' => $checkoutUrl,
            'psp_session_data' => Arr::only($data, ['order_id', 'checkout_id', 'checkout_url', 'status']),
        ];
    }

    /**
     * Verify a Tamara payment/order status. Tamara reports total_amount {amount, currency} as decimals.
     * An approved order is authorised here (card 3.13), but only when its total is $session's: one
     * for another amount is answered unauthorised with its amount, so the caller flags it for staff.
     * Only while $session still takes payments (card 3.16): otherwise it is answered failed, its
     * transaction failed and staff alerted, so a closed or already paid checkout is never paid twice.
     */
    public function verifyPayment(string $orderId, PaymentGateway $gateway, ?CheckoutSession $session = null): PspPaymentStatus
    {
        $config = $gateway->getServerConfig();
        $apiToken = $config['api_token'] ?? null;
        $baseUrl = PaymentGatewayType::TAMARA->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders([
                'Authorization' => "Bearer {$apiToken}",
            ])
                ->timeout(30)
                ->get("{$baseUrl}/orders/{$orderId}");
        } catch (\Throwable $e) {
            Log::error('Tamara verify connection error', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            throw new PspApiException('tamara', 'Verification connection error', null, 0, $e);
        }

        Log::info('Tamara verifyPayment response', [
            'order_id' => $orderId,
            'http_status' => $response->status(),
            'psp_status' => $response->json('status'),
        ]);

        if (! $response->successful()) {
            throw new PspApiException('tamara', 'Verification failed with status '.$response->status(), $response->json(), $response->status());
        }

        $data = $response->json();
        $status = strtolower($data['status'] ?? '');

        Log::info('Tamara verifyPayment mapped status', [
            'order_id' => $orderId,
            'raw_status' => $data['status'] ?? null,
            'normalized_status' => $status,
        ]);

        // Approved by the shopper, but Tamara only holds the payment once we authorise the order;
        // an approved order left unauthorised lapses.
        if ($status === 'approved') {
            $total = PspPaymentStatus::fromDecimal('authorized', $data['total_amount']['amount'] ?? null, $data['total_amount']['currency'] ?? null);

            if ($session && ! $this->sessions->acceptsPayment($session, 'tamara', $orderId, 'Tamara')) {
                return PspPaymentStatus::fromDecimal('failed', $total->amount, $total->currency);
            }

            if ($session && $total->amount !== null && ! $total->isFor((string) $session->amount, (string) $session->currency)) {
                Log::warning('Tamara order not authorised: its total is not the checkout total', ['order_id' => $orderId, 'session_uuid' => $session->session_uuid]);

                return $total;
            }

            $authorised = $this->authoriseOrder($orderId, $gateway, $data);

            if ($session) {
                $this->sessions->checkPaidTwice($session, 'tamara', $orderId, 'Tamara');
            }

            return $authorised;
        }

        $paid = PspPaymentStatus::fromDecimal($this->normalizeStatus($orderId, $data['status'] ?? null), $data['total_amount']['amount'] ?? null, $data['total_amount']['currency'] ?? null)->verified('tamara');

        // Card 10.8: new is a checkout the shopper has not approved at Tamara yet.
        return strtolower((string) ($data['status'] ?? '')) === 'new' ? $paid->forShopper() : $paid;
    }

    /**
     * @return string authorized|captured|failed|pending
     */
    private function normalizeStatus(string $orderId, mixed $status): string
    {
        return match (strtolower((string) $status)) {
            'authorised', 'authorized' => 'authorized',
            'fully_captured', 'partially_captured', 'captured' => 'captured',
            'declined', 'expired', 'canceled', 'cancelled', 'fully_refunded' => 'failed',
            'new', 'on_hold', 'authorise_pending', 'updated', 'approved' => 'pending',
            default => throw $this->unknownStatus($orderId, $status),
        };
    }

    /**
     * Authorise an approved order (POST /orders/{id}/authorise; idempotent at Tamara). Answers
     * {order_id, status: authorised (or fully_captured with auto-capture), authorized_amount}. Not
     * authorised: never reported paid, so no order is placed on "approved" alone.
     *
     * @param  array  $order  the GET /orders/{id} answer, for the total when the authorise answer has no amount
     *
     * @throws PspApiException when Tamara can't be reached
     * @throws PaymentUnverifiedException when Tamara does not authorise the order
     */
    public function authoriseOrder(string $orderId, PaymentGateway $gateway, array $order = []): PspPaymentStatus
    {
        $apiToken = $gateway->getServerConfig()['api_token'] ?? null;
        $baseUrl = PaymentGatewayType::TAMARA->getApiUrl($gateway->is_test_mode);

        try {
            $response = Http::withHeaders(['Authorization' => "Bearer {$apiToken}"])
                ->timeout(30)
                ->post("{$baseUrl}/orders/{$orderId}/authorise");
        } catch (\Throwable $e) {
            Log::error('Tamara authorise connection error', ['order_id' => $orderId, 'error' => $e->getMessage()]);
            throw new PspApiException('tamara', 'Authorise connection error', null, 0, $e);
        }

        if (! $response->successful()) {
            $errorCodes = $this->errorCodes($response->json());
            Log::error('Tamara authorise refused', ['order_id' => $orderId, 'http_status' => $response->status(), 'error_codes' => $errorCodes]);

            if ($response->serverError() || in_array($response->status(), [401, 403, 408, 429], true)) {
                throw new PspApiException('tamara', 'Authorise returned '.$response->status(), ['error_codes' => $errorCodes], $response->status());
            }

            // Approved but not authorised: not paid, not declined. Asked again; staff flagged if it stays so.
            throw new PaymentUnverifiedException('tamara', 'Authorise returned '.$response->status());
        }

        $data = $response->json() ?? [];
        $status = strtolower((string) ($data['status'] ?? ''));

        Log::info('Tamara order authorised', ['order_id' => $orderId, 'psp_status' => $status, 'auto_captured' => $data['auto_captured'] ?? null]);

        $paid = match ($status) {
            'authorised', 'authorized' => 'authorized',
            'fully_captured', 'partially_captured' => 'captured',
            default => throw new PaymentUnverifiedException('tamara', "Authorise answered status \"{$status}\""),
        };

        $amount = $data['authorized_amount'] ?? $order['total_amount'] ?? [];

        return PspPaymentStatus::fromDecimal($paid, $amount['amount'] ?? null, $amount['currency'] ?? null)->verified('tamara');
    }

    /**
     * "Test connection" (card 4.2): asks for an order id that can't exist. Tamara answers 404 to a
     * token it accepts and 401 to one it doesn't, including a token of the other environment.
     *
     * @throws ConnectionException
     */
    public function testConnection(PaymentGateway $gateway): ConnectionTestResult
    {
        $response = Http::withHeaders(['Authorization' => 'Bearer '.$gateway->getServerConfig()['api_token']])
            ->timeout(15)
            ->get(PaymentGatewayType::TAMARA->getApiUrl($gateway->is_test_mode).'/orders/'.Str::uuid());

        return match (true) {
            $response->successful(), $response->notFound() => ConnectionTestResult::ok('Tamara', $gateway->is_test_mode),
            in_array($response->status(), [401, 403], true) => ConnectionTestResult::rejected('Tamara', 'API token', $gateway->is_test_mode),
            default => ConnectionTestResult::unexpected('Tamara', $response, $response->json('message')),
        };
    }

    private function unknownStatus(string $orderId, mixed $status): PspApiException
    {
        Log::error('Tamara verifyPayment unknown status', ['order_id' => $orderId, 'psp_status' => $status]);

        return new PspApiException('tamara', 'Unknown payment status');
    }

    /**
     * Tamara's error codes only: its messages can echo the consumer's details.
     *
     * @return list<string>
     */
    private function errorCodes(mixed $body): array
    {
        $errors = is_array($body) && is_array($body['errors'] ?? null) ? $body['errors'] : [];

        return array_values(array_filter(array_map(
            fn ($error) => is_array($error) && is_string($error['error_code'] ?? null) ? $error['error_code'] : null,
            $errors,
        )));
    }

    private function buildCreateOrderPayload(CheckoutSession $session, ?string $language): array
    {
        $currency = strtoupper($session->currency);
        $money = fn (int $minor) => ['amount' => (float) (new Money($minor, $currency))->toDecimal(), 'currency' => $currency];
        $total = Money::fromDecimal((string) $session->amount, $currency)->amount;
        $address = $session->shipping_address ?? [];
        $countryCode = strtoupper($address['country_code'] ?? 'AE');

        // Store lines when it can price them all; else one line for the whole order. Either way
        // items + shipping - discount = the session amount.
        $items = $this->storeItems($session, $currency, $countryCode) ?? [[
            'reference_id' => $session->session_uuid,
            'name' => 'Order '.$session->session_uuid,
            'sku' => $session->session_uuid,
            'quantity' => 1,
            'unit_price' => $total,
            'total' => $total,
            'discount' => 0,
        ]];
        $difference = $total - array_sum(array_column($items, 'total'));

        $tamaraAddress = array_filter([
            'first_name' => $address['first_name'] ?? '',
            'last_name' => $address['last_name'] ?? '',
            'line1' => $address['address1'] ?? '',
            'line2' => $address['address2'] ?? null,
            'region' => $address['province'] ?? null,
            'postal_code' => $address['zip'] ?? null,
            'city' => $address['city'] ?? '',
            'country_code' => $countryCode,
            'phone_number' => $address['phone'] ?? $session->customer_phone,
        ], fn ($value) => $value !== null);

        return array_filter([
            'order_reference_id' => $session->session_uuid,
            'total_amount' => $money($total),
            'description' => 'Order '.$session->session_uuid,
            'country_code' => $countryCode,
            'payment_type' => 'PAY_BY_INSTALMENTS',
            'locale' => self::LOCALES[$language] ?? self::LOCALES['en'],
            'items' => array_map(fn (array $item) => [
                'reference_id' => $item['reference_id'],
                'type' => 'Physical',
                'name' => $item['name'],
                'sku' => $item['sku'],
                'quantity' => $item['quantity'],
                'unit_price' => $money($item['unit_price']),
                'discount_amount' => $money($item['discount']),
                'tax_amount' => $money(0),
                'total_amount' => $money($item['total']),
            ], $items),
            'consumer' => [
                'email' => $session->customer_email,
                'phone_number' => $session->customer_phone,
                'first_name' => $address['first_name'] ?? '',
                'last_name' => $address['last_name'] ?? '',
            ],
            'shipping_address' => $tamaraAddress,
            'billing_address' => $tamaraAddress,
            'tax_amount' => $money(0),
            'shipping_amount' => $money(max($difference, 0)),
            'discount' => $difference < 0 ? ['name' => 'Discount', 'amount' => $money(-$difference)] : null,
            'merchant_url' => [
                'success' => PaymentReturnUrls::url('tamara', 'success'),
                'failure' => PaymentReturnUrls::url('tamara', 'failure'),
                'cancel' => PaymentReturnUrls::url('tamara', 'cancel'),
                'notification' => PaymentReturnUrls::webhook('tamara'),
            ],
        ], fn ($value) => $value !== null);
    }

    /**
     * The session's lines with the store's names and current prices (amounts in minor units), or
     * null when the store can't price every line in the session currency.
     *
     * @return list<array{reference_id: string, name: string, sku: string, quantity: int, unit_price: int, total: int, discount: int}>|null
     */
    private function storeItems(CheckoutSession $session, string $currency, string $countryCode): ?array
    {
        $lines = array_map(
            fn (array $item) => new CartLineInput((string) ($item['variant_id'] ?? ''), (int) ($item['quantity'] ?? 1)),
            $session->line_items ?? [],
        );

        try {
            $context = CommerceContext::isCountry($countryCode) ? new CommerceContext(country: $countryCode) : null;
            $cart = $this->commerce->forTenant($session->tenant, $context)->createCart($lines);
        } catch (\Throwable $e) {
            Log::warning('Tamara: store could not price the order lines', ['session_uuid' => $session->session_uuid, 'error' => class_basename($e)]);

            return null;
        }

        if ($lines === [] || $cart->totalQuantity !== array_sum(array_map(fn (CartLineInput $line) => $line->quantity, $lines))) {
            return null;
        }

        $items = [];

        foreach ($cart->lines as $line) {
            $price = $line->variant->price;
            $full = $price->amount * $line->quantity;
            $lineTotal = $line->total ?? new Money($full, $price->currency);

            if ($price->currency !== $currency || $lineTotal->currency !== $currency) {
                return null;
            }

            $items[] = [
                'reference_id' => $line->variant->id,
                'name' => $line->productTitle,
                'sku' => $line->variant->sku ?: $line->variant->id,
                'quantity' => $line->quantity,
                'unit_price' => $price->amount,
                'total' => $lineTotal->amount,
                'discount' => max($full - $lineTotal->amount, 0),
            ];
        }

        return $items;
    }
}
