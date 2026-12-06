<?php

namespace Tests\Feature;

use App\Http\Resources\ThemeResource;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomeTabCache;
use Database\Seeders\ThemeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

class ThemeTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const THEME_SCHEMA = self::BASE_URI.'themes/v1/theme.schema.json';

    private static function contractsDir(): string
    {
        return dirname(__DIR__, 2).'/contracts';
    }

    private static function fixtureTheme(string $key): array
    {
        $json = file_get_contents(self::contractsDir()."/fixtures/home-v2/{$key}-default.json");

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR)['theme'];
    }

    public static function seededThemes(): array
    {
        return ['fashion' => ['fashion'], 'grocery' => ['grocery']];
    }

    public function test_migrations_seed_fashion_and_grocery(): void
    {
        $this->assertEqualsCanonicalizing(['fashion', 'grocery'], Theme::pluck('key')->all());
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(ThemeSeeder::class);
        $this->seed(ThemeSeeder::class);

        $this->assertSame(2, Theme::count());
    }

    public function test_seeder_does_not_rewrite_themes_whose_json_keys_were_reordered(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);
        $theme = Theme::where('key', 'fashion')->firstOrFail();
        $reorder = function (array $value) use (&$reorder): array {
            $value = array_map(fn ($item) => is_array($item) ? $reorder($item) : $item, $value);

            return array_is_list($value) ? $value : array_reverse($value, true);
        };
        DB::table('themes')->where('id', $theme->id)->update([
            'tokens' => json_encode($reorder($theme->tokens)),
            'allowed_sections' => json_encode($reorder($theme->allowed_sections)),
            'updated_at' => '2026-01-01 00:00:00',
        ]);
        $key = HomeTabCache::key($tenant->id, 'v2');

        $this->seed(ThemeSeeder::class);

        $this->assertSame('2026-01-01 00:00:00', DB::table('themes')->where('id', $theme->id)->value('updated_at'));
        $this->assertSame($key, HomeTabCache::key($tenant->id, 'v2'));

        // A missing token key is added back (and the cache bumped).
        DB::table('themes')->where('id', $theme->id)->update([
            'tokens' => json_encode(array_diff_key($theme->tokens, ['font_weights' => true])),
        ]);

        $this->seed(ThemeSeeder::class);

        $this->assertSame(['heading' => 600, 'price' => 600, 'button' => 500], $theme->fresh()->tokens['font_weights']);
        $this->assertNotSame($key, HomeTabCache::key($tenant->id, 'v2'));
    }

    public function test_seeder_keeps_values_staff_changed_and_creates_missing_themes(): void
    {
        $fashion = Theme::where('key', 'fashion')->firstOrFail();
        $fashion->applyDesignSystem([
            'spacing' => ['md' => 20],
            'section_gap' => 'lg',
            'font_weights' => ['heading' => 700, 'price' => 800, 'button' => 600],
            'color_roles' => ['selected_tab' => 'primary', 'price' => 'text_primary', 'button' => 'secondary'],
        ]);
        $fashion->name = 'Fashion (edited)';
        $fashion->save();
        $edited = $fashion->fresh()->only(['name', 'tokens', 'image_ratios', 'allowed_sections', 'default_order']);
        Theme::where('key', 'grocery')->delete();

        $this->seed(ThemeSeeder::class);

        $this->assertSame($edited, $fashion->fresh()->only(['name', 'tokens', 'image_ratios', 'allowed_sections', 'default_order']));
        $this->assertSame(self::fixtureTheme('grocery'), Theme::where('key', 'grocery')->firstOrFail()->toContract());
    }

    #[DataProvider('seededThemes')]
    public function test_serialized_theme_matches_theme_schema(string $key): void
    {
        $theme = Theme::where('key', $key)->firstOrFail()->fresh();
        $data = json_decode(json_encode((new ThemeResource($theme))->toArray(Request::create('/'))), false);

        $validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());

        $this->assertSame([], $validator->validate($data, self::THEME_SCHEMA));
    }

    #[DataProvider('seededThemes')]
    public function test_serialized_theme_equals_fixture_theme(string $key): void
    {
        $theme = Theme::where('key', $key)->firstOrFail()->fresh();
        $serialized = json_decode(json_encode($theme->toContract()), true);

        $this->assertSame(self::fixtureTheme($key), $serialized);
    }

    #[DataProvider('seededThemes')]
    public function test_seeder_values_equal_fixture_theme(string $key): void
    {
        $seeded = collect(ThemeSeeder::themes())->firstWhere('key', $key);

        $this->assertSame(self::fixtureTheme($key), json_decode(json_encode($seeded), true));
    }

    public function test_grocery_has_the_figma_tokens(): void
    {
        $grocery = Theme::where('key', 'grocery')->firstOrFail();
        $colors = $grocery->tokens['colors'];

        $this->assertSame(['#1D1D1B', '#FFED00', '#F9F9F9', '#F59E0B'], [$colors['primary'], $colors['secondary'], $colors['background'], $colors['warning']]);
        $this->assertSame(['en' => 'Nunito Sans', 'ar' => 'Cairo'], $grocery->tokens['typography']['font_family']);
        $this->assertSame(['sm' => 4, 'md' => 8, 'lg' => 12, 'pill' => 999], $grocery->tokens['radius']);
        $this->assertSame(['xs' => 4, 'sm' => 8, 'md' => 12, 'lg' => 16, 'xl' => 24], $grocery->tokens['spacing']);
        $this->assertSame(['12:5', '7:3', '9:5'], [$grocery->image_ratios['hero'], $grocery->image_ratios['banner'], $grocery->image_ratios['banner_half']]);
        $this->assertSame(['hero', 'tile_rail', 'shop_by_category'], array_slice($grocery->default_order, 0, 3));
        $this->assertNotContains('announcement_bar', $grocery->default_order);
        $this->assertNotContains('shop_by_brand', $grocery->default_order);
        $this->assertContains('announcement_bar', array_column($grocery->allowed_sections, 'type'));
        $this->assertContains('shop_by_brand', array_column($grocery->allowed_sections, 'type'));
    }

    public function test_figma_migration_updates_only_the_grocery_row_and_rolls_back_to_v1(): void
    {
        $migration = require database_path('migrations/2026_11_26_100000_update_grocery_theme_from_figma.php');
        $grocery = Theme::where('key', 'grocery')->firstOrFail();
        $fashion = Theme::where('key', 'fashion')->firstOrFail()->toContract();
        $figma = self::fixtureTheme('grocery');
        // The welcome ratio is added by a later migration (card 3.2), not by the Figma values.
        unset($figma['image_ratios']['welcome']);
        // So are the design system tokens (card 6.5).
        unset($figma['tokens']['section_gap'], $figma['tokens']['font_weights'], $figma['tokens']['color_roles']);

        $migration->down();

        $v1 = $grocery->fresh();
        $this->assertSame($grocery->id, $v1->id);
        $this->assertSame('Poppins', $v1->tokens['typography']['font_family']['en']);
        $this->assertSame('#1B8A4B', $v1->tokens['colors']['primary']);
        $this->assertArrayNotHasKey('elevation', $v1->tokens);
        $this->assertNotContains('tile_rail', array_column($v1->allowed_sections, 'type'));
        // v1.3 (card 6.5) requires the design system tokens, which a later migration adds.
        $v1Contract = $v1->toContract();
        $v1Contract['tokens'] += array_intersect_key(self::fixtureTheme('grocery')['tokens'], array_flip(['section_gap', 'font_weights', 'color_roles']));
        $this->assertSame([], (new JsonSchemaValidator(self::BASE_URI, self::contractsDir()))
            ->validate(json_decode(json_encode($v1Contract), false), self::THEME_SCHEMA), 'v1 values are valid v1.1');

        $migration->up();
        $migration->up();

        $this->assertSame($grocery->id, $grocery->fresh()->id);
        $this->assertSame($figma, json_decode(json_encode($grocery->fresh()->toContract()), true));
        $this->assertSame($fashion, Theme::where('key', 'fashion')->firstOrFail()->toContract());
        $this->assertSame(2, Theme::count());
    }

    public function test_welcome_ratio_migration_adds_the_ratio_once_and_rolls_back(): void
    {
        $migration = require database_path('migrations/2026_12_02_100000_add_welcome_ratio_to_themes.php');

        foreach (['fashion', 'grocery'] as $key) {
            $this->assertSame('3:4', Theme::where('key', $key)->value('image_ratios')['welcome'] ?? null, $key);
        }

        $migration->down();

        foreach (['fashion', 'grocery'] as $key) {
            $this->assertArrayNotHasKey('welcome', Theme::where('key', $key)->firstOrFail()->image_ratios);
        }

        $migration->up();
        $grocery = Theme::where('key', 'grocery')->firstOrFail();
        $grocery->image_ratios = [...$grocery->image_ratios, 'welcome' => '9:16'];
        $grocery->save();
        $migration->up();

        $this->assertSame(self::fixtureTheme('fashion'), Theme::where('key', 'fashion')->firstOrFail()->toContract());
        $this->assertSame('9:16', $grocery->fresh()->image_ratios['welcome'], 'A ratio staff changed is kept.');
    }

    public function test_new_tenant_defaults_to_fashion_theme(): void
    {
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        $this->assertSame('fashion', $tenant->theme->key);
    }

    public function test_tenant_can_use_grocery_theme(): void
    {
        $grocery = Theme::where('key', 'grocery')->firstOrFail();
        $tenant = Tenant::create(['name' => 'Fresh Mart', 'status' => 'active', 'theme_id' => $grocery->id]);

        $this->assertSame('grocery', $tenant->fresh()->theme->key);
    }

    public function test_migration_assigns_fashion_to_existing_tenants(): void
    {
        $migration = require database_path('migrations/2026_11_24_100100_add_theme_id_to_tenants_table.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('tenants', 'theme_id'));

        DB::table('tenants')->insert(['name' => 'Legacy', 'app_key' => 'legacy-key', 'status' => 'active']);
        DB::table('themes')->where('key', 'grocery')->delete();

        $migration->up();

        $tenant = Tenant::where('app_key', 'legacy-key')->firstOrFail();
        $this->assertSame('fashion', $tenant->theme->key);
        $this->assertSame(2, Theme::count());
    }
}
