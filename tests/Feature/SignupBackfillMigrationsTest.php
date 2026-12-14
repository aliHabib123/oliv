<?php

namespace Tests\Feature;

use App\Models\Addon;
use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Card 7.3 QA: the backfills of the plan slug and the purchase add-on key never produce two equal
 * values, so their unique indexes can be built on any existing data.
 */
class SignupBackfillMigrationsTest extends TestCase
{
    use RefreshDatabase;

    private function migration(string $file): Migration
    {
        return require database_path('migrations/'.$file);
    }

    public function test_plan_slugs_are_unique_even_when_a_name_looks_like_a_suffixed_one(): void
    {
        $migration = $this->migration('2026_12_25_100000_add_slug_and_is_popular_to_packages_table.php');
        $migration->down();

        // Two plans named Growth (the second becomes growth-2) and one named "Growth 2".
        foreach ([[1, 'Growth'], [2, 'Growth'], [3, 'Growth 2'], [4, '!!!'], [5, '???']] as [$id, $name]) {
            DB::table('packages')->insert(['id' => $id, 'name' => $name, 'price' => 0, 'features' => json_encode(['Feature' => '']), 'is_active' => true, 'sort_order' => 0]);
        }

        $migration->up();

        $this->assertSame(
            [1 => 'growth', 2 => 'growth-2', 3 => 'growth-2-3', 4 => 'plan', 5 => 'plan-5'],
            DB::table('packages')->orderBy('id')->pluck('slug', 'id')->all(),
        );
        $this->assertSame(['Feature'], json_decode(DB::table('packages')->where('id', 1)->value('features'), true));
    }

    public function test_a_purchase_of_a_deleted_add_on_gets_a_key_no_add_on_id_can_have(): void
    {
        $migration = $this->migration('2026_12_24_120000_add_addon_key_to_addon_purchases_table.php');
        $migration->down();

        $tenant = Tenant::create(['name' => 'Client', 'status' => 'active']);
        $purchase = fn (?int $addonId, int $id) => DB::table('addon_purchases')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'addon_id' => $addonId, 'addon_name' => 'Extra', 'unit' => 'once',
            'quantity' => 1, 'amount' => 370, 'currency' => 'aed', 'source' => 'dashboard',
            'stripe_checkout_session_id' => 'cs_same', 'paid_at' => now(),
        ]);

        // Purchase 1's add-on was deleted; add-on 1 is a real one bought in the same session.
        $addon = Addon::create(['name' => 'Store accounts', 'is_active' => true]);
        $this->assertSame(1, $addon->id);
        $purchase(null, 1);
        $purchase($addon->id, 2);

        $migration->up();

        $this->assertSame(
            [1 => 'deleted-1', 2 => '1'],
            DB::table('addon_purchases')->orderBy('id')->pluck('addon_key', 'id')->map(fn ($key) => (string) $key)->all(),
        );
    }
}
