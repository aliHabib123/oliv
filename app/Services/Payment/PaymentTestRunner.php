<?php

namespace App\Services\Payment;

use App\Enums\PaymentGatewayType;
use App\Exceptions\PspApiException;
use App\Models\PaymentGateway;
use App\Models\PaymentTestRun;
use App\Models\User;
use App\Support\CurrencyExponent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * "Test payment" in the portal (card 5.2): a small sandbox payment through the provider's hosted
 * page, opened by staff, then the provider's answer (return + status check) and its webhook.
 * Lives in PaymentTestRun only: no checkout session, transaction, cart or Shopify order.
 */
class PaymentTestRunner
{
    /** Currencies offered per provider; the first is the default. */
    public const CURRENCIES = [
        'tabby' => ['AED', 'SAR', 'KWD'],
        'tamara' => ['SAR', 'AED'],
        'tap' => ['KWD', 'SAR', 'AED', 'BHD', 'QAR', 'OMR'],
        'amazon_payment_services' => ['AED', 'SAR'],
    ];

    /** Country (Tamara order, phone prefix) per currency. */
    private const COUNTRIES = [
        'AED' => ['AE', '971'], 'SAR' => ['SA', '966'], 'KWD' => ['KW', '965'],
        'BHD' => ['BH', '973'], 'QAR' => ['QA', '974'], 'OMR' => ['OM', '968'],
    ];

    /** The test buyer sent to Tabby and Tamara (Tabby's documented sandbox "success" buyer). */
    public const TEST_EMAIL = 'otp.success@tabby.ai';

    public const TEST_PHONE = '500000001';

    /** Only sandbox gateways of a provider with a hosted page. */
    public static function supports(PaymentGateway $gateway): bool
    {
        return $gateway->is_test_mode && PaymentConnectionTester::supports($gateway);
    }

    /** 10 in two-decimal currencies, 1 in three-decimal ones (KWD, BHD, OMR). */
    public static function amountFor(string $currency): string
    {
        return CurrencyExponent::format(CurrencyExponent::for($currency) >= 3 ? '1' : '10', $currency);
    }

    public function start(PaymentGateway $gateway, string $currency, ?User $user = null): PaymentTestRun
    {
        $currency = strtoupper($currency);

        if (! self::supports($gateway) || ! in_array($currency, self::CURRENCIES[$gateway->gateway_type], true)) {
            throw new \InvalidArgumentException('Test payment is not available for this gateway or currency.');
        }

        $run = PaymentTestRun::create([
            'tenant_id' => $gateway->tenant_id,
            'payment_gateway_id' => $gateway->id,
            'user_id' => $user?->id,
            'gateway_type' => $gateway->gateway_type,
            'amount' => self::amountFor($currency),
            'currency' => $currency,
        ]);

        $label = $run->type()->getLabel();

        try {
            $created = match ($run->type()) {
                PaymentGatewayType::TABBY => $this->createTabby($run, $gateway),
                PaymentGatewayType::TAMARA => $this->createTamara($run, $gateway),
                PaymentGatewayType::TAP => $this->createTap($run, $gateway),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => ['reference' => null, 'url' => null],
            };
        } catch (ConnectionException) {
            $created = ConnectionTestResult::unreachable($label);
        }

        if ($created instanceof ConnectionTestResult) {
            $run->update(['status' => PaymentTestRun::STATUS_CREATE_FAILED, 'status_message' => $created->withoutSecretsOf($gateway)->message]);
        } else {
            $run->update(['status' => PaymentTestRun::STATUS_WAITING, 'psp_reference' => $created['reference'], 'payment_url' => $created['url']]);
        }

        Log::info('Payment test run started', ['tenant_id' => $run->tenant_id, 'payment_gateway_id' => $gateway->id, 'test_run' => $run->uuid, 'status' => $run->status]);

        return $run;
    }

    /** Asks the provider how the payment stands and records paid / declined / still waiting. */
    public function check(PaymentTestRun $run): PaymentTestRun
    {
        // Never ask the provider once the gateway left Test Mode (or is gone).
        if ($run->status === PaymentTestRun::STATUS_CREATE_FAILED || ! $run->gateway || ! self::supports($run->gateway)) {
            return $run;
        }

        $gateway = $run->gateway;
        $label = $run->type()->getLabel();

        try {
            $status = match ($run->type()) {
                PaymentGatewayType::TABBY => $run->psp_reference ? app(TabbyService::class)->verifyPayment($run->psp_reference, $gateway)->status : 'pending',
                PaymentGatewayType::TAP => $run->psp_reference ? app(TapService::class)->verifyPayment($run->psp_reference, $gateway)->status : 'pending',
                PaymentGatewayType::TAMARA => $this->tamaraStatus($run, $gateway),
                PaymentGatewayType::AMAZON_PAYMENT_SERVICES => $this->apsStatus($run, $gateway),
            };
            $message = null;
        } catch (PspApiException|ConnectionException $e) {
            $status = null;
            $message = "{$label} did not give the payment's status yet. Try \"Check now\" again in a minute.";
        }

        $result = match ($status) {
            'authorized', 'captured' => PaymentTestRun::STATUS_PAID,
            'failed' => PaymentTestRun::STATUS_DECLINED,
            default => $run->hasResult() ? $run->status : PaymentTestRun::STATUS_WAITING,
        };

        $run->update(['status' => $result, 'status_message' => $message, 'checked_at' => now()]);

        return $run;
    }

    /** The browser came back from the hosted page. The outcome is only noted; the status comes from the provider. */
    public function returned(PaymentTestRun $run, string $outcome): PaymentTestRun
    {
        $run->update(['return_outcome' => mb_substr($outcome, 0, 100), 'returned_at' => now()]);

        return $this->check($run);
    }

    /**
     * A provider webhook for a test run: checked with the gateway's own secret like a real one,
     * recorded on the run and nothing else. Returns false when $pspReference is no test run.
     */
    public function webhook(string $type, string $pspReference, Request $request): bool
    {
        $run = PaymentTestRun::where('gateway_type', $type)->where('psp_reference', $pspReference)->first();

        if (! $run) {
            return false;
        }

        $this->recordWebhook($run, $request);

        return true;
    }

    public function recordWebhook(PaymentTestRun $run, Request $request): void
    {
        $gateway = $run->gateway;
        $verifier = app(WebhookVerificationService::class);
        $config = $gateway?->getServerConfig() ?? [];

        $verified = match ($run->type()) {
            PaymentGatewayType::TABBY => $verifier->verifyTabbySignature($request, (string) ($config['secret_key'] ?? '')),
            PaymentGatewayType::TAMARA => $verifier->verifyTamaraSignature($request, (string) ($config['notification_webhook_id'] ?? '')),
            PaymentGatewayType::TAP => $verifier->verifyTapSignature($request, (string) ($config['secret_key'] ?? '')),
            default => false,
        };

        // A verified webhook is never overwritten by a later one that fails the check.
        if (! $verified && $run->webhook_status === PaymentTestRun::WEBHOOK_VERIFIED) {
            return;
        }

        $event = $request->input('event_type') ?? $request->input('status');

        $run->update([
            'webhook_status' => $verified ? PaymentTestRun::WEBHOOK_VERIFIED : PaymentTestRun::WEBHOOK_REJECTED,
            'webhook_event' => is_string($event) ? substr($event, 0, 100) : null,
            'webhook_received_at' => now(),
        ]);

        Log::info('Payment test run webhook', ['test_run' => $run->uuid, 'gateway_type' => $run->gateway_type, 'verified' => $verified]);

        if ($verified) {
            $this->check($run);
        }
    }

    /**
     * Amazon Payment Services' hosted page takes a signed form POST: the fields the staff browser posts.
     *
     * @return array{action: string, fields: array<string, string>}
     */
    public function apsForm(PaymentTestRun $run): array
    {
        $gateway = $run->gateway;
        $config = $gateway->getServerConfig();

        $fields = [
            'command' => 'PURCHASE',
            'access_code' => (string) $config['access_code'],
            'merchant_identifier' => (string) $config['merchant_identifier'],
            'merchant_reference' => $run->merchant_reference,
            'amount' => (string) CurrencyExponent::toMinor((string) $run->amount, $run->currency),
            'currency' => $run->currency,
            'language' => 'en',
            'customer_email' => self::TEST_EMAIL,
            'order_description' => 'YottoCode test payment',
            'return_url' => route('payments.test-run.return', ['run' => $run, 'outcome' => 'return']),
        ];
        $fields['signature'] = (string) app(AmazonPaymentService::class)->signFor($fields, $gateway);

        return [
            'action' => PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl(true).'/FortAPI/paymentPage',
            'fields' => $fields,
        ];
    }

    /** Whether APS's signed answer on the return page matches (only when the SHA response phrase is saved). */
    public function apsReturnSigned(PaymentTestRun $run, array $params): ?bool
    {
        $signature = $params['signature'] ?? null;
        $expected = app(AmazonPaymentService::class)->signFor($params, $run->gateway, response: true);

        return $expected === null ? null : (is_string($signature) && hash_equals($expected, $signature));
    }

    /** @return array{reference: string, url: string}|ConnectionTestResult */
    private function createTabby(PaymentTestRun $run, PaymentGateway $gateway): array|ConnectionTestResult
    {
        $config = $gateway->getServerConfig();

        // One host for sandbox and live: a live key here would make a real checkout.
        if (! str_starts_with((string) $config['secret_key'], 'sk_test_')) {
            return ConnectionTestResult::wrongMode('Tabby', 'secret key', true, 'sk_test_');
        }

        [, $prefix] = self::COUNTRIES[$run->currency];

        $response = Http::withToken((string) $config['secret_key'])
            ->timeout(30)
            ->post(PaymentGatewayType::TABBY->getApiUrl(true).'/api/v2/checkout', [
                'payment' => [
                    'amount' => (string) $run->amount,
                    'currency' => $run->currency,
                    'description' => 'YottoCode test payment',
                    'buyer' => ['email' => self::TEST_EMAIL, 'phone' => "+{$prefix}".self::TEST_PHONE, 'name' => 'YottoCode Test'],
                    'shipping_address' => ['address' => 'Test street 1', 'city' => 'Test city', 'zip' => '00000'],
                    'order' => [
                        'reference_id' => $run->merchant_reference,
                        'items' => [['title' => 'Test payment', 'quantity' => 1, 'unit_price' => (string) $run->amount, 'category' => 'test']],
                    ],
                ],
                'lang' => 'en',
                'merchant_code' => $config['merchant_code'] ?? 'default',
                'merchant_urls' => $this->returnUrls($run, ['success', 'cancel', 'failure']),
            ]);

        $url = $response->json('configuration.available_products.installments.0.web_url');
        $id = $response->json('payment.id') ?? $response->json('id');

        if ($response->successful() && is_string($url) && is_string($id)) {
            return ['reference' => $id, 'url' => $url];
        }

        if ($response->successful()) {
            return ConnectionTestResult::failed('Tabby made the payment but offered no payment page for it (status: '.ConnectionTestResult::text($response->json('status')).'). Tabby may have declined the test buyer or amount.');
        }

        return $this->refused('Tabby', 'secret key', $response, $response->json('error') ?? $response->json('message'));
    }

    /** @return array{reference: string, url: string}|ConnectionTestResult */
    private function createTamara(PaymentTestRun $run, PaymentGateway $gateway): array|ConnectionTestResult
    {
        [$country, $prefix] = self::COUNTRIES[$run->currency];
        $money = fn (string $amount) => ['amount' => (float) $amount, 'currency' => $run->currency];
        $address = ['first_name' => 'YottoCode', 'last_name' => 'Test', 'line1' => 'Test street 1', 'city' => 'Test city', 'country_code' => $country, 'phone_number' => "+{$prefix}".self::TEST_PHONE];

        $response = Http::withToken((string) $gateway->getServerConfig()['api_token'])
            ->timeout(30)
            ->post(PaymentGatewayType::TAMARA->getApiUrl(true).'/checkout', [
                'order_reference_id' => $run->merchant_reference,
                'total_amount' => $money((string) $run->amount),
                'description' => 'YottoCode test payment',
                'country_code' => $country,
                'payment_type' => 'PAY_BY_INSTALMENTS',
                'locale' => 'en_US',
                'items' => [[
                    'reference_id' => $run->merchant_reference,
                    'type' => 'Physical',
                    'name' => 'Test payment',
                    'sku' => 'yottocode-test',
                    'quantity' => 1,
                    'unit_price' => $money((string) $run->amount),
                    'discount_amount' => $money('0'),
                    'tax_amount' => $money('0'),
                    'total_amount' => $money((string) $run->amount),
                ]],
                'consumer' => ['email' => self::TEST_EMAIL, 'phone_number' => "+{$prefix}".self::TEST_PHONE, 'first_name' => 'YottoCode', 'last_name' => 'Test'],
                'shipping_address' => $address,
                'billing_address' => $address,
                'tax_amount' => $money('0'),
                'shipping_amount' => $money('0'),
                'merchant_url' => [...$this->returnUrls($run, ['success', 'failure', 'cancel']), 'notification' => PaymentReturnUrls::webhook('tamara')],
            ]);

        $id = $response->json('order_id');
        $url = $response->json('checkout_url');

        if ($response->successful() && is_string($id) && is_string($url)) {
            return ['reference' => $id, 'url' => $url];
        }

        return $this->refused('Tamara', 'API token', $response, $response->json('message'));
    }

    /** @return array{reference: string, url: string}|ConnectionTestResult */
    private function createTap(PaymentTestRun $run, PaymentGateway $gateway): array|ConnectionTestResult
    {
        $config = $gateway->getServerConfig();
        $secretKey = (string) $config['secret_key'];

        if (! str_starts_with($secretKey, 'sk_test_')) {
            return ConnectionTestResult::wrongMode('Tap', 'secret key', true, 'sk_test_');
        }

        [, $prefix] = self::COUNTRIES[$run->currency];

        $response = Http::withToken($secretKey)
            ->timeout(30)
            ->post(PaymentGatewayType::TAP->getApiUrl(true).'/v2/charges', array_filter([
                'amount' => (float) $run->amount,
                'currency' => $run->currency,
                'threeDSecure' => true,
                'save_card' => false,
                'description' => 'YottoCode test payment',
                'reference' => ['transaction' => $run->merchant_reference, 'order' => $run->merchant_reference],
                'customer' => ['first_name' => 'YottoCode', 'last_name' => 'Test', 'email' => self::TEST_EMAIL, 'phone' => ['country_code' => $prefix, 'number' => self::TEST_PHONE]],
                'source' => ['id' => 'src_all'],
                'post' => ['url' => route('payments.test-run.tap-webhook', ['run' => $run])],
                'redirect' => ['url' => route('payments.test-run.return', ['run' => $run, 'outcome' => 'redirect'])],
                'merchant' => filled($config['merchant_id'] ?? null) ? ['id' => $config['merchant_id']] : null,
            ]));

        $id = $response->json('id');
        $url = $response->json('transaction.url');

        if ($response->successful() && is_string($id) && is_string($url)) {
            return ['reference' => $id, 'url' => $url];
        }

        return $this->refused('Tap', 'secret key', $response, $response->json('errors.0.description') ?? $response->json('message'));
    }

    private function tamaraStatus(PaymentTestRun $run, PaymentGateway $gateway): string
    {
        if (! $run->psp_reference) {
            return 'pending';
        }

        // Read only: a test order is never authorised or captured.
        $response = Http::withToken((string) $gateway->getServerConfig()['api_token'])
            ->timeout(30)
            ->get(PaymentGatewayType::TAMARA->getApiUrl(true).'/orders/'.rawurlencode($run->psp_reference));

        if (! $response->successful()) {
            throw new PspApiException('tamara', 'Test payment status failed with '.$response->status());
        }

        return match (strtolower((string) $response->json('status'))) {
            'approved', 'authorised', 'authorized', 'fully_captured', 'partially_captured' => 'authorized',
            'declined', 'expired', 'canceled', 'cancelled' => 'failed',
            default => 'pending',
        };
    }

    private function apsStatus(PaymentTestRun $run, PaymentGateway $gateway): string
    {
        $config = $gateway->getServerConfig();
        $payload = [
            'query_command' => 'CHECK_STATUS',
            'merchant_identifier' => $config['merchant_identifier'],
            'access_code' => $config['access_code'],
            'merchant_reference' => $run->merchant_reference,
            'language' => 'en',
        ];
        $payload['signature'] = (string) app(AmazonPaymentService::class)->signFor($payload, $gateway);

        $response = Http::asJson()->timeout(30)
            ->post(PaymentGatewayType::AMAZON_PAYMENT_SERVICES->getApiUrl(true).'/FortAPI/paymentApi', $payload);

        $code = (string) $response->json('response_code');

        // Not found: the staff member has not paid yet.
        if (strlen($code) === 5 && substr($code, 2) === '036') {
            return 'pending';
        }

        if (! in_array($code, ['12000', '14000'], true) || $response->json('merchant_reference') !== $run->merchant_reference) {
            throw new PspApiException('amazon_payment_services', 'Test payment status failed with '.$code);
        }

        $fortId = $response->json('fort_id');

        if (is_scalar($fortId) && (string) $fortId !== '' && ! $run->psp_reference) {
            $run->psp_reference = (string) $fortId;
        }

        return match ((string) $response->json('transaction_status')) {
            '02', '04', '14' => 'authorized',
            '03', '05', '06', '08', '10', '11', '13', '17' => 'failed',
            default => 'pending',
        };
    }

    /** @return array<string, string> */
    private function returnUrls(PaymentTestRun $run, array $outcomes): array
    {
        return collect($outcomes)
            ->mapWithKeys(fn (string $outcome) => [$outcome => route('payments.test-run.return', ['run' => $run, 'outcome' => $outcome])])
            ->all();
    }

    private function refused(string $provider, string $what, Response $response, mixed $message): ConnectionTestResult
    {
        return in_array($response->status(), [401, 403], true)
            ? ConnectionTestResult::rejected($provider, $what, true)
            : ConnectionTestResult::unexpected($provider, $response, $message);
    }
}
