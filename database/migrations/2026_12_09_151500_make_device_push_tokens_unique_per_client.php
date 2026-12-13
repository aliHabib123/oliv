<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 3.15: a push token is unique within one client instead of across all clients, so one
 * client's registration can't collide with (or fail on) another's. Duplicates the new or the
 * restored index wouldn't allow are removed first, keeping each device's most recently
 * active row; rolling back can therefore drop rows another client registered for the same
 * push token.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->keepLatest(['tenant_id', 'push_token']);

        $global = Schema::hasIndex('device_tokens', ['push_token'], 'unique');

        Schema::table('device_tokens', function (Blueprint $table) use ($global): void {
            if ($global) {
                $table->dropUnique(['push_token']);
            }
            $table->unique(['tenant_id', 'push_token']);
        });
    }

    public function down(): void
    {
        $this->keepLatest(['push_token']);

        Schema::table('device_tokens', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'push_token']);
            $table->unique('push_token');
        });
    }

    /**
     * @param  list<string>  $columns
     */
    private function keepLatest(array $columns): void
    {
        DB::table('device_tokens')
            ->select($columns)
            ->groupBy($columns)
            ->havingRaw('count(*) > 1')
            ->get()
            ->each(function (object $group) use ($columns): void {
                $rows = DB::table('device_tokens')->where(array_combine($columns, array_map(fn (string $column) => $group->{$column}, $columns)));

                $keep = (clone $rows)->orderByDesc('last_active_at')->orderByDesc('id')->value('id');

                (clone $rows)->where('id', '!=', $keep)->delete();
            });
    }
};
