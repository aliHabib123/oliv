<?php

use App\Services\Welcome\LegacyIntroConverter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Card 3.2: converts each client's old intro (tenants.intro_config) into welcome screens
 * (tenants.welcome_screens, welcome/v1). Only clients with an intro and no welcome screens
 * yet are touched, so it is safe to run again. intro_config is kept as-is for
 * /v1/introduction. Anything that can't be mapped is logged by the converter.
 */
return new class extends Migration
{
    public function up(): void
    {
        $converter = new LegacyIntroConverter;

        DB::table('tenants')
            ->whereNull('welcome_screens')
            ->whereNotNull('intro_config')
            ->lazyById()
            ->each(function (object $row) use ($converter): void {
                $intro = json_decode((string) $row->intro_config, true);
                $welcome = $converter->convert(is_array($intro) ? $intro : [], ['tenant_id' => $row->id]);

                if ($welcome !== null) {
                    DB::table('tenants')->where('id', $row->id)->update(['welcome_screens' => json_encode($welcome)]);
                }
            });
    }

    public function down(): void
    {
        //
    }
};
