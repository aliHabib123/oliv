<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Every migration must run up and back down without application models (models get renamed;
 * migrations are frozen in time). Card 2.3 QA: the January layout-copy migration still used
 * the deleted HomeLayout model, so migrate:reset failed.
 *
 * Runs on the test SQLite database, then leaves it migrated and flags RefreshDatabase to
 * migrate again, so later tests are unaffected.
 */
class MigrationsRoundTripTest extends TestCase
{
    private const LAYOUT_COPY = 'database/migrations/2026_01_27_211502_migrate_existing_tenant_layouts_to_home_layouts_table.php';

    protected function tearDown(): void
    {
        Artisan::call('migrate:fresh');
        RefreshDatabaseState::$migrated = false;

        parent::tearDown();
    }

    public function test_migrate_fresh_then_reset(): void
    {
        $this->assertSame(0, Artisan::call('migrate:fresh'));
        $this->assertTrue(Schema::hasTable('home_tabs'));
        $this->assertTrue(Schema::hasTable('presets'));

        $this->assertSame(0, Artisan::call('migrate:reset'), Artisan::output());
        $this->assertSame(['migrations'], array_values(array_diff(
            array_column(Schema::getTables(), 'name'),
            ['sqlite_sequence'],
        )));

        $this->assertSame(0, Artisan::call('migrate'), 'Migrates again after a reset.');
    }

    public function test_rename_migrations_can_run_again(): void
    {
        Artisan::call('migrate:fresh');

        foreach (['2026_11_25_100000_rename_home_layouts_to_home_tabs.php', '2026_11_25_100100_rename_templates_to_presets.php'] as $file) {
            $migration = require base_path("database/migrations/{$file}");

            // Already applied: running up() again is a no-op, not an error.
            $migration->up();
        }

        $this->assertTrue(Schema::hasTable('home_tabs'));
        $this->assertFalse(Schema::hasTable('home_layouts'));
        $this->assertTrue(Schema::hasIndex('home_tabs', 'home_tabs_tenant_id_category_handle_unique'));
        $this->assertTrue(Schema::hasTable('presets'));
        $this->assertFalse(Schema::hasTable('templates'));
    }

    public function test_layout_copy_migration_runs_without_models(): void
    {
        Artisan::call('migrate:fresh');

        // Put the schema back to where it was when this migration was written.
        $later = array_values(array_filter(
            glob(database_path('migrations/*.php')),
            fn (string $path) => basename($path) > basename(self::LAYOUT_COPY),
        ));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => count($later) + 1]), Artisan::output());
        $this->assertTrue(Schema::hasTable('home_layouts'));

        $layout = [['type' => 'banner', 'title' => 'Sale', 'image_url' => 'https://cdn.test/a.jpg']];

        $withLayout = DB::table('tenants')->insertGetId(['name' => 'A', 'status' => 'active', 'home_layout' => json_encode($layout), 'app_key' => 'key-a']);
        $hasDefault = DB::table('tenants')->insertGetId(['name' => 'B', 'status' => 'active', 'home_layout' => json_encode($layout), 'app_key' => 'key-b']);
        DB::table('tenants')->insert(['name' => 'C', 'status' => 'active', 'home_layout' => null, 'app_key' => 'key-c']);
        DB::table('home_layouts')->insert(['tenant_id' => $hasDefault, 'is_default' => true, 'layout_data' => '[]', 'name' => 'Existing', 'status' => 'active']);

        $migration = require base_path(self::LAYOUT_COPY);
        $migration->up();

        $copied = DB::table('home_layouts')->where('tenant_id', $withLayout)->sole();
        $this->assertSame($layout, json_decode($copied->layout_data, true));
        $this->assertSame('Default Layout', $copied->name);
        $this->assertSame(1, DB::table('home_layouts')->where('tenant_id', $hasDefault)->count(), 'Existing default kept, no copy.');
        $this->assertSame(2, DB::table('home_layouts')->count());

        $migration->down();
        $this->assertSame(0, DB::table('home_layouts')->count());

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
    }
}
