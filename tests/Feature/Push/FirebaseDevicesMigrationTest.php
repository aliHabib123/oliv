<?php

namespace Tests\Feature\Push;

use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Card 3.20: OneSignal devices are removed and new devices default to Firebase; the Firebase
 * columns on tenants come and go with their migration.
 */
class FirebaseDevicesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const DEVICES = 'database/migrations/2026_12_11_100100_switch_device_tokens_to_firebase.php';

    private const TENANTS = 'database/migrations/2026_12_11_100000_add_firebase_to_tenants_table.php';

    public function test_onesignal_devices_are_removed_and_firebase_is_the_default(): void
    {
        $migration = require base_path(self::DEVICES);
        $tenant = Tenant::create(['name' => 'A', 'status' => 'active']);
        $migration->down();
        DB::table('device_tokens')->insert([
            ['tenant_id' => $tenant->id, 'push_token' => 'player-id', 'provider' => 'onesignal', 'created_at' => now(), 'updated_at' => now()],
            ['tenant_id' => $tenant->id, 'push_token' => 'fcm-token', 'provider' => 'firebase', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $migration->up();

        $this->assertSame(['fcm-token'], DB::table('device_tokens')->pluck('push_token')->all());
        DB::table('device_tokens')->insert(['tenant_id' => $tenant->id, 'push_token' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('firebase', DB::table('device_tokens')->where('push_token', 'new')->value('provider'));
    }

    public function test_the_tenant_columns_roll_back(): void
    {
        $migration = require base_path(self::TENANTS);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('tenants', 'firebase_service_account'));

        $migration->up();
        $this->assertTrue(Schema::hasColumns('tenants', ['firebase_service_account', 'firebase_android_config', 'firebase_ios_config']));
    }
}
