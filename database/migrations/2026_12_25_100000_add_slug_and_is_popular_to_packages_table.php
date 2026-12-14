<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Card 7.3: a plan has a stable slug for sign-up links (/subscriptions?plan=growth) and can be
     * marked "Most popular". Its features become a plain list of lines, in the order shown.
     */
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table) {
            $table->string('slug')->nullable()->after('name');
            $table->boolean('is_popular')->default(false)->after('is_active');
        });

        $taken = [];

        foreach (DB::table('packages')->orderBy('id')->get(['id', 'name', 'features']) as $package) {
            $slug = Str::slug($package->name) ?: 'plan';
            $slug = in_array($slug, $taken, true) ? $slug.'-'.$package->id : $slug;
            $taken[] = $slug;

            $features = json_decode((string) $package->features, true);

            DB::table('packages')->where('id', $package->id)->update([
                'slug' => $slug,
                // Was feature => description, of which the sign-up page showed only the feature.
                'features' => is_array($features) ? json_encode(array_is_list($features) ? $features : array_map('strval', array_keys($features))) : null,
            ]);
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->string('slug')->nullable(false)->change();
            $table->unique('slug');
        });
    }

    public function down(): void
    {
        foreach (DB::table('packages')->whereNotNull('features')->get(['id', 'features']) as $package) {
            $features = json_decode((string) $package->features, true);

            if (is_array($features) && array_is_list($features)) {
                DB::table('packages')->where('id', $package->id)->update([
                    'features' => json_encode((object) array_fill_keys(array_map('strval', $features), '')),
                ]);
            }
        }

        Schema::table('packages', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn(['slug', 'is_popular']);
        });
    }
};
