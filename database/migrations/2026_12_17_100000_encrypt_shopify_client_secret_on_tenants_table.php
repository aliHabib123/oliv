<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 6.3: tenants.shopify_client_secret is cast `encrypted`. Ciphertext needs a text column;
 * values that already decrypt are left alone, so a re-run is safe. SQLite keeps its column: it has
 * no length limit, and rebuilding tenants there would cascade-delete every client's rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('tenants', function (Blueprint $table) {
                $table->text('shopify_client_secret')->nullable()->change();
            });
        }

        $this->rewrite(fn (string $value) => $this->decrypts($value) ? null : Crypt::encryptString($value));
    }

    public function down(): void
    {
        $this->rewrite(fn (string $value) => $this->decrypts($value) ? Crypt::decryptString($value) : null);

        if (DB::getDriverName() !== 'sqlite') {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('shopify_client_secret')->nullable()->change();
            });
        }
    }

    /** @param  callable(string): ?string  $convert  the new value, or null to leave the row as it is */
    private function rewrite(callable $convert): void
    {
        DB::table('tenants')
            ->whereNotNull('shopify_client_secret')
            ->where('shopify_client_secret', '!=', '')
            ->select(['id', 'shopify_client_secret'])
            ->chunkById(100, function ($tenants) use ($convert) {
                foreach ($tenants as $tenant) {
                    $value = $convert((string) $tenant->shopify_client_secret);

                    if ($value !== null) {
                        DB::table('tenants')->where('id', $tenant->id)->update(['shopify_client_secret' => $value]);
                    }
                }
            });
    }

    private function decrypts(string $value): bool
    {
        try {
            Crypt::decryptString($value);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }
};
