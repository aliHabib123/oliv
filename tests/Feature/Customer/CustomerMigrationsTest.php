<?php

namespace Tests\Feature\Customer;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Card 2.4's migrations roll back cleanly and run again.
 */
class CustomerMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATIONS = [
        '2026_12_05_100000_create_customer_tokens_table.php',
        '2026_12_05_100100_create_customer_wishlist_items_table.php',
        '2026_12_05_100200_add_customer_id_to_checkout_sessions_table.php',
    ];

    public function test_migrations_are_reversible(): void
    {
        foreach (array_reverse(self::MIGRATIONS) as $file) {
            (require database_path("migrations/{$file}"))->down();
        }

        $this->assertFalse(Schema::hasTable('customer_tokens'));
        $this->assertFalse(Schema::hasTable('customer_wishlist_items'));
        $this->assertFalse(Schema::hasColumn('checkout_sessions', 'customer_id'));
        $this->assertTrue(Schema::hasColumn('checkout_sessions', 'customer_phone'));

        foreach (self::MIGRATIONS as $file) {
            (require database_path("migrations/{$file}"))->up();
        }

        $this->assertTrue(Schema::hasColumns('customer_tokens', ['tenant_id', 'token_hash', 'customer_id', 'platform_token', 'expires_at', 'revoked_at']));
        $this->assertTrue(Schema::hasColumns('customer_wishlist_items', ['tenant_id', 'customer_id', 'product_id', 'created_at']));
        $this->assertTrue(Schema::hasColumn('checkout_sessions', 'customer_id'));
    }
}
