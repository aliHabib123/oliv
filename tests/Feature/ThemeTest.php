<?php

namespace Tests\Feature;

use App\Http\Resources\ThemeResource;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Home\HomeLayoutCache;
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
        $key = HomeLayoutCache::key($tenant->id, 'v2');

        $this->seed(ThemeSeeder::class);

        $this->assertSame('2026-01-01 00:00:00', DB::table('themes')->where('id', $theme->id)->value('updated_at'));
        $this->assertSame($key, HomeLayoutCache::key($tenant->id, 'v2'));

        DB::table('themes')->where('id', $theme->id)->update(['name' => 'Old name']);

        $this->seed(ThemeSeeder::class);

        $this->assertSame('Fashion', $theme->fresh()->name);
        $this->assertNotSame($key, HomeLayoutCache::key($tenant->id, 'v2'));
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
