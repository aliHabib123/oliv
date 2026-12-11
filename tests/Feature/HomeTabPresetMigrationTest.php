<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Card 2.3 migrations: home_layouts -> home_tabs, templates -> presets,
 * industry -> theme_id, industry / layout_html / layout_css dropped.
 * Runs on the test database (SQLite); see the migrations for the MySQL path.
 */
class HomeTabPresetMigrationTest extends TestCase
{
    use RefreshDatabase;

    /** The first of the four card 2.3 migrations. */
    private const FIRST_CARD_23_MIGRATION = '2026_11_25_100000_rename_home_layouts_to_home_tabs';

    /** Rolls back the card 2.3 migrations and every migration that came after them. */
    private function rollBackCard23(): void
    {
        $steps = DB::table('migrations')->where('migration', '>=', self::FIRST_CARD_23_MIGRATION)->count();
        $this->assertGreaterThanOrEqual(4, $steps);

        Artisan::call('migrate:rollback', ['--step' => $steps]);
    }

    public function test_rollback_restores_old_tables_and_migrating_again_keeps_the_data(): void
    {
        $this->rollBackCard23();

        $this->assertTrue(Schema::hasTable('home_layouts'));
        $this->assertTrue(Schema::hasTable('templates'));
        $this->assertFalse(Schema::hasTable('home_tabs'));
        $this->assertFalse(Schema::hasTable('presets'));
        $this->assertTrue(Schema::hasColumns('templates', ['industry', 'layout_html', 'layout_css']));
        $this->assertTrue(Schema::hasIndex('home_layouts', 'home_layouts_tenant_id_category_handle_unique'));

        $tenantId = DB::table('tenants')->insertGetId(['name' => 'Acme', 'status' => 'active', 'app_key' => 'key-1', 'created_at' => now(), 'updated_at' => now()]);
        $tabId = DB::table('home_layouts')->insertGetId([
            'tenant_id' => $tenantId, 'category_handle' => 'women', 'is_default' => false,
            'layout_data' => '[{"type":"new_releases","data":{"limit":4}}]', 'sections' => null,
            'name' => 'Women', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Artisan::call('migrate');

        $this->assertTrue(Schema::hasTable('home_tabs'));
        $this->assertFalse(Schema::hasTable('home_layouts'));
        $this->assertTrue(Schema::hasIndex('home_tabs', 'home_tabs_tenant_id_category_handle_unique'));
        $this->assertTrue(Schema::hasIndex('home_tabs', 'home_tabs_tenant_id_is_default_index'));
        $this->assertTrue(Schema::hasIndex('home_tabs', 'idx_tenant_category_status'));
        // Card 3.7 dropped layout_data after turning a tab without sections into sections.
        $this->assertFalse(Schema::hasColumn('home_tabs', 'layout_data'));
        $this->assertSame(4, json_decode(DB::table('home_tabs')->find($tabId)->sections, true)[0]['props']['limit']);

        // Deleting the client still cascades to its tabs after the rename.
        DB::table('tenants')->where('id', $tenantId)->delete();
        $this->assertSame(0, DB::table('home_tabs')->count());
    }

    public function test_industry_maps_to_a_theme_and_unmapped_presets_are_logged(): void
    {
        $this->rollBackCard23();

        $rows = [
            'Fashion' => 'fashion',
            'Perfume' => 'perfume',
            'Grocery' => 'food_grocery',
            'Pets' => 'pet_products',
            'No industry' => null,
            'Old value' => 'restaurant',
        ];

        foreach ($rows as $name => $industry) {
            DB::table('templates')->insert([
                'name' => $name, 'industry' => $industry, 'layout_json' => '[]',
                'layout_html' => '<div></div>', 'layout_css' => 'div{}', 'is_active' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        Log::spy();

        Artisan::call('migrate');

        $themes = DB::table('themes')->pluck('key', 'id');
        // The starter templates of card 6.13 are added by a later migration; only the converted rows are checked here.
        $mapped = DB::table('presets')->whereIn('name', array_keys($rows))->pluck('theme_id', 'name')->map(fn ($id) => $id === null ? null : $themes[$id]);

        $this->assertSame([
            'Fashion' => 'fashion',
            'Perfume' => 'fashion',
            'Grocery' => 'grocery',
            'Pets' => 'fashion',
            'No industry' => null,
            'Old value' => null,
        ], $mapped->all());

        $this->assertFalse(Schema::hasColumn('presets', 'industry'));
        $this->assertFalse(Schema::hasColumn('presets', 'layout_html'));
        $this->assertFalse(Schema::hasColumn('presets', 'layout_css'));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'Preset has no theme') && $context['industry'] === 'restaurant')
            ->once();
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context) => str_contains($message, 'Preset has no theme') && $context['industry'] === null)
            ->once();

        // Rolling back brings industry back from the theme (best effort). Later migrations go first.
        Artisan::call('migrate:rollback', ['--step' => DB::table('migrations')->where('migration', '>=', '2026_11_25_100200_add_theme_id_to_presets_table')->count()]);

        $this->assertSame('food_grocery', DB::table('presets')->where('name', 'Grocery')->value('industry'));
        $this->assertSame('fashion', DB::table('presets')->where('name', 'Perfume')->value('industry'));
        $this->assertNull(DB::table('presets')->where('name', 'Old value')->value('industry'));
    }
}
