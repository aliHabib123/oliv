<?php

namespace Tests\Feature\Customer;

use App\Models\CheckoutSession;
use App\Models\CustomerToken;
use App\Services\Commerce\Data\CartLineInput;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Our token follows the store session: once the store ends it (e.g. a password change on
 * the web store), routes that never call the store stop accepting ours too, within the
 * re-check interval. Checkout after payment never fails on the token.
 */
class CustomerSessionRecheckTest extends CustomerApiTestCase
{
    public function test_a_token_whose_store_session_ended_stops_working_on_db_only_routes(): void
    {
        [$token] = $this->signIn();
        $this->customerApi('POST', 'wishlist/add', ['product_ids' => ['p1']], $token)->assertOk();
        $this->store->sessions = [];

        // Checked again at most every 5 minutes.
        $this->customerApi('GET', 'wishlist', token: $token)->assertOk();

        Carbon::setTestNow(now()->addMinutes(6));
        $this->assertError($this->customerApi('GET', 'wishlist', token: $token), 401, 'token_invalid');
        $this->assertNotNull(CustomerToken::sole()->revoked_at);
    }

    public function test_a_live_store_session_keeps_working_and_is_checked_again_later(): void
    {
        [$token] = $this->signIn();

        Carbon::setTestNow(now()->addMinutes(6));
        $this->customerApi('GET', 'wishlist', token: $token)->assertOk();
        $this->assertSame(now()->toDateTimeString(), CustomerToken::sole()->last_used_at->toDateTimeString());
    }

    public function test_a_store_outage_does_not_sign_the_shopper_out(): void
    {
        [$token] = $this->signIn();
        $this->store->customersDown = true;

        Carbon::setTestNow(now()->addMinutes(6));
        $this->customerApi('GET', 'wishlist', token: $token)->assertOk();
        $this->assertNull(CustomerToken::sole()->revoked_at);

        // Checked again on the next use once the store is back.
        $this->store->customersDown = false;
        $this->store->sessions = [];
        $this->assertError($this->customerApi('GET', 'wishlist', token: $token), 401, 'token_invalid');
    }

    public function test_checkout_never_links_a_session_from_a_token_the_store_ended(): void
    {
        [$token] = $this->signIn();
        $this->store->sessions = [];
        $cart = $this->store->createCart([new CartLineInput('fake-product-1-v1')]);

        Carbon::setTestNow(now()->addMinutes(6));
        $this->assertError($this->postJson('/api/v1/checkout/session', [
            'cart_id' => $cart->id,
            'customer' => ['email' => 'sara@example.com', 'phone' => '+971500000000'],
            'shipping_address' => $this->address(),
            'amount' => '149.00',
            'currency' => 'AED',
        ], ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-12345', 'X-Customer-Token' => $token, 'Idempotency-Key' => (string) Str::uuid()]), 401, 'token_invalid');

        $this->assertSame(0, CheckoutSession::count());
    }

    public function test_record_payment_and_confirm_ignore_an_invalid_token(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->customerApi('POST', 'logout', token: $token)->assertOk();
        $headers = ['X-App-Key' => $this->tenant->app_key, 'X-Device-ID' => 'device-12345', 'X-Customer-Token' => $token];

        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'amount' => '149.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'customer_id' => $customerId,
            'shipping_address' => [],
            'line_items' => [],
        ]);

        $this->postJson('/api/v1/checkout/confirm', ['session_id' => $session->session_uuid], $headers)
            ->assertOk()
            ->assertJsonPath('status', 'order_created');

        $this->postJson('/api/v1/checkout/record-payment', ['session_id' => (string) Str::uuid(), 'psp_type' => 'tabby', 'psp_transaction_id' => 'tx-1'], $headers)
            ->assertNotFound()
            ->assertJsonPath('error', 'Session not found');

        // Before payment the same token is still refused.
        $this->assertError($this->getJson('/api/v1/cart', $headers), 401, 'token_invalid');
    }
}
