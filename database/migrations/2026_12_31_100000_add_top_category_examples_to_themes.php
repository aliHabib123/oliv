<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Card 8.7: each industry (theme) names a few typical top-level categories, shown to clients when they
 * pick theirs ("The first groups shoppers see and browse from, like Men, Women and Kids"). Staff edit
 * them on Industries; this ships the built-in ones. Portal-only: the app never reads them.
 */
return new class extends Migration
{
    private const EXAMPLES = [
        'fashion' => ['Men', 'Women', 'Kids'],
        'grocery' => ['Fruit & veg', 'Dairy', 'Bakery'],
    ];

    public function up(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->json('top_category_examples')->nullable()->after('industry_examples');
        });

        // Written directly: portal-only, so no client's cached theme or Home changes.
        foreach (self::EXAMPLES as $key => $examples) {
            DB::table('themes')
                ->where('key', $key)
                ->whereNull('top_category_examples')
                ->update(['top_category_examples' => json_encode($examples)]);
        }
    }

    public function down(): void
    {
        Schema::table('themes', function (Blueprint $table): void {
            $table->dropColumn('top_category_examples');
        });
    }
};
