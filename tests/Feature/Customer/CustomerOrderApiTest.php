<?php

namespace Tests\Feature\Customer;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\ShopifyOrderMapping;
use App\Services\Commerce\Data\Address;
use App\Services\Commerce\Data\FulfillmentStatus;
use App\Services\Commerce\Data\Image;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use App\Services\Commerce\Data\OrderLine;
use App\Services\Commerce\Data\PaymentStatus;
use App\Services\Commerce\Data\Shipment;
use App\Services\Commerce\Data\ShipmentItem;
use App\Services\Commerce\Data\Tracking;
use Illuminate\Support\Str;

class CustomerOrderApiTest extends CustomerApiTestCase
{
    private function addOrder(string $customerId, string $id, string $number, array $attributes = []): Order
    {
        $order = new Order(...$attributes + [
            'id' => $id,
            'number' => $number,
            'total' => new Money(38900, 'AED'),
            'subtotal' => new Money(36400, 'AED'),
            'paymentStatus' => PaymentStatus::Paid,
            'fulfillmentStatus' => FulfillmentStatus::Unfulfilled,
            'createdAt' => '2026-11-20T12:14:03+04:00',
            'lines' => [new OrderLine('Linen Wrap Abaya', 1), new OrderLine('Silk Hijab', 2)],
        ]);

        $this->store->orders[$id] = $order;
        $this->store->orderCustomers[$id] = $customerId;

        return $order;
    }

    public function test_order_history_pages_newest_first(): void
    {
        [$token, $customerId] = $this->signIn();
        foreach (range(1, 3) as $i) {
            $this->addOrder($customerId, "fake-order-10{$i}", "#110{$i}");
        }
        $this->addOrder('someone-else', 'fake-order-999', '#1999');

        $first = $this->assertContract($this->customerApi('GET', 'orders', ['first' => 2], $token)->assertOk(), 'orders');

        $this->assertSame(['#1103', '#1102'], array_column($first->json('data'), 'number'));
        $first->assertJsonPath('page.has_next_page', true)
            ->assertJsonPath('data.0.item_count', 3)
            ->assertJsonPath('data.0.created_at', '2026-11-20T08:14:03Z')
            ->assertJsonPath('data.0.tracking_status', 'order_placed')
            ->assertJsonPath('data.0.total', ['amount' => 38900, 'currency' => 'AED']);

        $last = $this->assertContract($this->customerApi('GET', 'orders', ['first' => 2, 'after' => $first->json('page.end_cursor')], $token)->assertOk(), 'orders');
        $this->assertSame(['#1101'], array_column($last->json('data'), 'number'));
        $last->assertJsonPath('page', ['has_next_page' => false, 'end_cursor' => null]);
    }

    public function test_no_orders(): void
    {
        [$token] = $this->signIn();

        $this->assertContract($this->customerApi('GET', 'orders', token: $token)->assertOk(), 'orders')
            ->assertExactJson(['ok' => true, 'data' => [], 'page' => ['has_next_page' => false, 'end_cursor' => null]]);
    }

    public function test_page_size_is_1_to_50(): void
    {
        [$token] = $this->signIn();

        $this->assertError($this->customerApi('GET', 'orders', ['first' => 51], $token), 422, 'validation_failed');
        $this->assertError($this->customerApi('GET', 'orders', ['first' => 0], $token), 422, 'validation_failed');
    }

    public function test_order_detail_uses_the_saved_address_keys(): void
    {
        [$token, $customerId] = $this->signIn();
        $address = new Address('Sara', 'Ali', 'Building 12, Al Wasl Road', 'Apartment 1404', 'Dubai', 'Dubai', 'United Arab Emirates', null, '+971501234567', 'DU', 'AE', 'Jumeirah 1');
        $this->addOrder($customerId, 'fake-order-1142', '#1142', [
            'shipping' => new Money(2500, 'AED'),
            'tax' => new Money(0, 'AED'),
            'discount' => new Money(4000, 'AED'),
            'paymentMethod' => 'Cash on Delivery (COD)',
            'fulfillmentStatus' => FulfillmentStatus::Fulfilled,
            'email' => 'sara.ali@example.com',
            'shippingAddress' => $address,
            'lines' => [
                new OrderLine('Linen Wrap Abaya', 1, new Money(25900, 'AED'), 'Sand / M', 'ABY-LIN-SND-M', 'fake-variant-1', 'fake-product-1',
                    new Image('https://cdn.example.com/abaya.jpg', 'Abaya', 1200, 1600), ['Color' => 'Sand', 'Size' => 'M'], new Money(29900, 'AED')),
                new OrderLine('Silk Hijab', 2, new Money(10500, 'AED')),
            ],
            'shipments' => [new Shipment('fake-fulfillment-1', 'success', [new Tracking('Aramex', '345', 'https://aramex.example/345')], [new ShipmentItem('Linen Wrap Abaya', 1)],
                '2026-11-20T14:02:00Z', '2026-11-21T09:45:12Z', '2026-11-21T09:45:12Z')],
        ]);

        $response = $this->assertContract($this->customerApi('GET', 'order', ['id' => 'fake-order-1142'], $token)->assertOk(), 'order');

        $response->assertJsonPath('data.tracking_status', 'delivered')
            ->assertJsonPath('data.discount', ['amount' => 4000, 'currency' => 'AED'])
            ->assertJsonPath('data.payment_method', 'Cash on Delivery (COD)')
            ->assertJsonPath('data.shipping_address', [
                'first_name' => 'Sara', 'last_name' => 'Ali', 'address1' => 'Building 12, Al Wasl Road', 'address2' => 'Apartment 1404',
                'city' => 'Dubai', 'province' => 'Jumeirah 1', 'province_code' => 'DU', 'country_code' => 'AE', 'zip' => null, 'phone' => '+971501234567',
            ])
            ->assertJsonPath('data.billing_address', null)
            ->assertJsonPath('data.lines.0.options', ['Color' => 'Sand', 'Size' => 'M'])
            ->assertJsonPath('data.lines.0.unit_price', ['amount' => 29900, 'currency' => 'AED'])
            ->assertJsonPath('data.lines.0.product_id', 'fake-product-1');
        // A line without options still sends an object.
        $this->assertStringContainsString('"options":{}', $response->getContent());
    }

    public function test_someone_elses_order_is_not_found(): void
    {
        [$token] = $this->signIn();
        [, $otherCustomerId] = $this->signIn(email: 'layla@example.com');
        $this->addOrder($otherCustomerId, 'fake-order-theirs', '#2001');

        $this->assertError($this->customerApi('GET', 'order', ['id' => 'fake-order-theirs'], $token), 404, 'not_found');
        $this->assertError($this->customerApi('GET', 'order', ['id' => 'fake-order-404'], $token), 404, 'not_found');
        $this->assertError($this->customerApi('GET', 'order', [], $token), 422, 'validation_failed');
    }

    public function test_an_app_checkout_order_names_the_psp_used(): void
    {
        [$token, $customerId] = $this->signIn();
        $this->addOrder($customerId, 'fake-order-app', '#1201');
        $session = CheckoutSession::create([
            'tenant_id' => $this->tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'psp_type' => 'tabby',
            'amount' => '389.00',
            'currency' => 'AED',
            'customer_email' => 'sara.ali@example.com',
            'customer_phone' => '+971501234567',
            'customer_id' => $customerId,
            'shipping_address' => [],
            'line_items' => [],
        ]);
        $transaction = PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tabby',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => '389.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);
        ShopifyOrderMapping::create([
            'tenant_id' => $this->tenant->id,
            'checkout_session_id' => $session->id,
            'payment_transaction_id' => $transaction->id,
            'shopify_order_id' => 'fake-order-app',
            'shopify_order_name' => '#1201',
        ]);

        $this->assertContract($this->customerApi('GET', 'order', ['id' => 'fake-order-app'], $token)->assertOk(), 'order')
            ->assertJsonPath('data.payment_method', 'Tabby');
    }
}
