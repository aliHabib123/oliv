<?php

namespace Tests\Feature;

use App\Models\AppConfiguration;
use App\Models\CheckoutSession;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Card M3.1: POST /v1/checkout/session refuses a basket below the client's minimum order
 * (portal > Checkout options, app_configurations.config checkout.minimum_order_amount, minor
 * units of checkout.currency). The subtotal is after discounts, before delivery: the request's
 * `subtotal`, or `amount` when the app doesn't send one. No setting means no check.
 */
class CheckoutMinimumOrderTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        // Cart and checkout routes need the shopper's device id (card S1).
        $this->withHeader('X-Device-ID', 'test-device-1');

        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['name' => 'Fresh Mart', 'status' => 'active']);
    }

    private function minimum(?array $checkout): void
    {
        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => $checkout === null ? ['basic' => ['app_name' => 'Fresh Mart']] : ['checkout' => $checkout]]);
    }

    private function createSession(array $overrides = []): TestResponse
    {
        return $this->postJson('/api/v1/checkout/session', [
            'line_items' => [['variant_id' => 'gid://shopify/ProductVariant/1', 'quantity' => 2]],
            'customer' => ['email' => 'shopper@example.com', 'phone' => '+971500000000'],
            'shipping_address' => [
                'first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => '1 Market St',
                'city' => 'Dubai', 'country_code' => 'AE', 'zip' => '00000',
            ],
            'amount' => '60.00',
            'currency' => 'AED',
            ...$overrides,
        ], ['X-App-Key' => $this->tenant->app_key, 'Idempotency-Key' => (string) Str::uuid()]);
    }

    public static function amounts(): array
    {
        return [
            'below' => ['59.99', 422],
            'equal' => ['60.00', 201],
            'equal without decimals' => ['60', 201],
            'above' => ['60.01', 201],
        ];
    }

    #[DataProvider('amounts')]
    public function test_aed_minimum_of_60(string $amount, int $status): void
    {
        $this->minimum(['currency' => 'AED', 'minimum_order_amount' => 6000]);

        $response = $this->createSession(['amount' => $amount])->assertStatus($status);

        if ($status === 422) {
            $response->assertExactJson([
                'ok' => false,
                'error' => 'minimum_order_not_met',
                'message' => 'The basket is below the minimum order amount.',
                'minimum_order_amount' => 6000,
                'subtotal_amount' => 5999,
                'currency' => 'AED',
            ]);
            $this->assertSame(0, CheckoutSession::count(), 'No session is created.');
        } else {
            $response->assertJson(['ok' => true, 'amount' => $amount, 'currency' => 'AED']);
        }
    }

    public function test_no_setting_means_no_check(): void
    {
        $this->createSession(['amount' => '0.01'])->assertCreated();

        $this->minimum(null);
        $this->createSession(['amount' => '0.01'])->assertCreated();

        AppConfiguration::where('tenant_id', $this->tenant->id)->update(['config' => json_encode(['checkout' => ['free_delivery_threshold' => 15000]])]);
        $this->createSession(['amount' => '0.01'])->assertCreated();
    }

    public function test_subtotal_after_discounts_before_delivery_is_checked_when_sent(): void
    {
        $this->minimum(['currency' => 'AED', 'minimum_order_amount' => 6000]);

        // 55 of goods + 10 delivery: the total is over the minimum, the subtotal isn't.
        $this->createSession(['amount' => '65.00', 'subtotal' => '55.00'])
            ->assertStatus(422)
            ->assertJson(['error' => 'minimum_order_not_met', 'subtotal_amount' => 5500]);

        $this->createSession(['amount' => '70.00', 'subtotal' => '60.00'])->assertCreated();
    }

    public function test_amounts_in_exponent_notation_are_rejected(): void
    {
        $this->minimum(['currency' => 'AED', 'minimum_order_amount' => 6000]);

        $this->createSession(['amount' => '65.00', 'subtotal' => '1e1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('subtotal');

        $this->createSession(['amount' => '5e1'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('amount');

        $this->assertSame(0, CheckoutSession::count());
    }

    public function test_kwd_minimum_uses_three_decimals(): void
    {
        $this->minimum(['currency' => 'KWD', 'minimum_order_amount' => 10505]);

        $this->createSession(['amount' => '10.504', 'currency' => 'KWD'])
            ->assertStatus(422)
            ->assertJson(['minimum_order_amount' => 10505, 'subtotal_amount' => 10504, 'currency' => 'KWD']);

        $this->createSession(['amount' => '10.505', 'currency' => 'kwd'])->assertCreated();
    }

    public function test_session_in_another_currency_is_not_blocked_and_is_logged(): void
    {
        Log::spy();
        $this->minimum(['currency' => 'AED', 'minimum_order_amount' => 6000]);

        $this->createSession(['amount' => '5.00', 'currency' => 'USD'])->assertCreated();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'Minimum order not checked')
            && $context['session_currency'] === 'USD'
            && $context['minimum_order_currency'] === 'AED');
    }
}
