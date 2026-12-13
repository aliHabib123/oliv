<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Card 3.2: adds the `welcome` image ratio (themes contract v1.2, optional) to the built-in
 * themes, for welcome screen images (contracts/welcome/v1). Only adds the key when it is
 * missing, so it can run again and never overwrites a ratio staff changed. down() removes it.
 * Cached /v1/home answers pick the change up within HomeTabCache::TTL (5 minutes).
 */
return new class extends Migration
{
    private const RATIOS = [
        'fashion' => '3:4',
        'grocery' => '3:4',
    ];

    public function up(): void
    {
        foreach (self::RATIOS as $key => $ratio) {
            $this->change($key, function (array $ratios) use ($ratio): array {
                $ratios['welcome'] ??= $ratio;

                return $ratios;
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::RATIOS) as $key) {
            $this->change($key, function (array $ratios): array {
                unset($ratios['welcome']);

                return $ratios;
            });
        }
    }

    private function change(string $key, Closure $change): void
    {
        $row = DB::table('themes')->where('key', $key)->first();

        if (! $row) {
            return;
        }

        $ratios = json_decode((string) $row->image_ratios, true) ?: [];
        $changed = $change($ratios);

        if ($changed !== $ratios) {
            DB::table('themes')->where('key', $key)->update([
                'image_ratios' => json_encode($changed),
                'updated_at' => now(),
            ]);
        }
    }
};
