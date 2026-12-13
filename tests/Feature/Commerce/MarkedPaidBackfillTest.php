<?php

namespace Tests\Feature\Commerce;

use App\Models\CheckoutSession;
use App\Models\PaymentTransaction;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MarkedPaidBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_only_marks_rows_created_before_the_migration(): void
    {
        $migration = require database_path('migrations/2026_11_24_110000_add_marked_paid_at_to_shopify_orders_mapping_table.php');
        $migration->down();

        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $this->freezeTime();

        $old = $this->mappingRow($tenant, now()->subDay());
        $new = $this->mappingRow($tenant, now());

        $migration->up();

        $this->assertSame(now()->subDay()->toDateTimeString(), DB::table('shopify_orders_mapping')->find($old)->marked_paid_at);
        $this->assertNull(DB::table('shopify_orders_mapping')->find($new)->marked_paid_at);
    }

    private function mappingRow(Tenant $tenant, $createdAt): int
    {
        $session = CheckoutSession::create([
            'tenant_id' => $tenant->id,
            'session_uuid' => (string) Str::uuid(),
            'idempotency_key' => (string) Str::uuid(),
            'status' => CheckoutSession::STATUS_ORDER_CREATED,
            'amount' => '10.00',
            'currency' => 'AED',
            'customer_email' => 'sara@example.com',
            'customer_phone' => '+971500000000',
            'shipping_address' => [],
            'line_items' => [],
        ]);
        $transaction = PaymentTransaction::create([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'psp_type' => 'tabby',
            'status' => PaymentTransaction::STATUS_CAPTURED,
            'amount' => '10.00',
            'currency' => 'AED',
            'idempotency_key' => (string) Str::uuid(),
        ]);

        return DB::table('shopify_orders_mapping')->insertGetId([
            'tenant_id' => $tenant->id,
            'checkout_session_id' => $session->id,
            'payment_transaction_id' => $transaction->id,
            'shopify_order_id' => 'order-'.$session->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
