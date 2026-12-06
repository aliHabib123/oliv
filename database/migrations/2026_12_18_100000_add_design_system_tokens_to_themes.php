<?php

use App\Models\Theme;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Card 6.5: themes contract v1.3 makes tokens.section_gap, tokens.font_weights and
 * tokens.color_roles required. Fills them on every theme row: Fashion and Grocery by key, any
 * other theme gets the Fashion-style standard (gap "md", weights 600/600/500, accent tabs and
 * prices, primary buttons). Only missing keys are added, so a re-run never overwrites values
 * staff set on the Design system page. The keys go right after tokens.spacing, where the
 * contract fixtures have them. down() removes the three keys. Each changed theme's clients get
 * their cached Home and landing pages forgotten, so /v1/home serves the keys straight away.
 */
return new class extends Migration
{
    private const STANDARD = [
        'section_gap' => 'md',
        'font_weights' => ['heading' => 600, 'price' => 600, 'button' => 500],
        'color_roles' => ['selected_tab' => 'accent', 'price' => 'accent', 'button' => 'primary'],
    ];

    private const BY_KEY = [
        'fashion' => self::STANDARD,
        'grocery' => [
            'section_gap' => 'xl',
            'font_weights' => ['heading' => 800, 'price' => 800, 'button' => 800],
            'color_roles' => ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'primary'],
        ],
    ];

    public function up(): void
    {
        $this->each(function (string $key, array $tokens): array {
            $added = array_diff_key(self::BY_KEY[$key] ?? self::STANDARD, $tokens);

            if ($added === []) {
                return $tokens;
            }

            $at = array_search('spacing', array_keys($tokens), true);
            $at = $at === false ? count($tokens) : $at + 1;

            return array_slice($tokens, 0, $at, true) + $added + array_slice($tokens, $at, null, true);
        });
    }

    public function down(): void
    {
        $this->each(function (string $key, array $tokens): array {
            unset($tokens['section_gap'], $tokens['font_weights'], $tokens['color_roles']);

            return $tokens;
        });
    }

    private function each(Closure $change): void
    {
        foreach (DB::table('themes')->orderBy('id')->get(['id', 'key', 'tokens']) as $row) {
            $tokens = json_decode((string) $row->tokens, true) ?: [];
            $changed = $change($row->key, $tokens);

            if ($changed !== $tokens) {
                DB::table('themes')->where('id', $row->id)->update([
                    'tokens' => json_encode($changed),
                    'updated_at' => now(),
                ]);

                Theme::forgetClientCaches($row->id, $row->key);
            }
        }
    }
};
