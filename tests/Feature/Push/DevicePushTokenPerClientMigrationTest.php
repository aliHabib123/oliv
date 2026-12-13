<?php

namespace Tests\Feature\Push;

use App\Models\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Card 3.15: device_tokens.push_token moves from globally unique to unique per client, both
 * ways, removing the duplicates the target index wouldn't allow (newest activity kept).
 */
class DevicePushTokenPerClientMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_12_09_151500_make_device_push_tokens_unique_per_client.php';

    private function insert(Tenant $tenant, string $pushToken, ?string $lastActive, ?string $customerId = null): int
    {
        return DB::table('device_tokens')->insertGetId([
            'tenant_id' => $tenant->id, 'push_token' => $pushToken, 'provider' => 'onesignal', 'customer_id' => $customerId,
            'last_active_at' => $lastActive, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_down_keeps_the_most_recently_active_row_per_push_token_and_up_restores_per_client(): void
    {
        $migration = require base_path(self::MIGRATION);
        [$a, $b] = [Tenant::create(['name' => 'A', 'status' => 'active']), Tenant::create(['name' => 'B', 'status' => 'active'])];
        $this->insert($a, 'shared', now()->subDay()->toDateTimeString(), 'c-1');
        $newest = $this->insert($b, 'shared', now()->toDateTimeString());
        $only = $this->insert($a, 'only-a', null);

        $migration->down();

        $this->assertSame([$newest, $only], DB::table('device_tokens')->orderBy('id')->pluck('id')->all());
        $this->assertTrue(Schema::hasIndex('device_tokens', ['push_token'], 'unique'));
        $this->assertFalse(Schema::hasIndex('device_tokens', ['tenant_id', 'push_token'], 'unique'));

        $migration->up();

        $this->assertFalse(Schema::hasIndex('device_tokens', ['push_token'], 'unique'));
        $this->assertTrue(Schema::hasIndex('device_tokens', ['tenant_id', 'push_token'], 'unique'));
        $this->insert($a, 'shared', null);
        $this->assertSame(2, DB::table('device_tokens')->where('push_token', 'shared')->count());

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insert($a, 'shared', null);
    }

    public function test_up_removes_duplicates_within_one_client(): void
    {
        $migration = require base_path(self::MIGRATION);
        $tenant = Tenant::create(['name' => 'A', 'status' => 'active']);
        $migration->down();
        Schema::table('device_tokens', fn ($table) => $table->dropUnique(['push_token']));

        $this->insert($tenant, 'dup', null);
        $kept = $this->insert($tenant, 'dup', now()->toDateTimeString(), 'c-1');
        $this->insert($tenant, 'dup', now()->subDay()->toDateTimeString());

        $migration->up();

        $this->assertSame([$kept], DB::table('device_tokens')->pluck('id')->all());
        $this->assertTrue(Schema::hasIndex('device_tokens', ['tenant_id', 'push_token'], 'unique'));
    }
}
