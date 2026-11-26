<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Card 3.11: cached /v1/payment-settings answers may still hold Tamara's api_token and APS's
 * access_code; forget every client's so the next request builds it without them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tenants')->orderBy('id')->chunkById(500, function ($tenants) {
            foreach ($tenants as $tenant) {
                Cache::forget("payment_settings:{$tenant->id}");
            }
        });
    }

    public function down(): void {}
};
