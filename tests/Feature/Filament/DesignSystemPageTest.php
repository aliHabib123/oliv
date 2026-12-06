<?php

namespace Tests\Feature\Filament;

use App\Filament\Pages\DesignSystem;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 6.5: the staff Design system page edits a theme's spacing scale, section gap, font
 * weights and colour roles (themes contract v1.3); /v1/home serves what was saved.
 */
class DesignSystemPageTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_12_18_100000_add_design_system_tokens_to_themes.php';

    private const DESIGN_KEYS = ['section_gap', 'font_weights', 'color_roles'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();
    }

    private function theme(string $key): Theme
    {
        return Theme::where('key', $key)->firstOrFail();
    }

    private function fixtureTokens(string $key): array
    {
        $json = file_get_contents(base_path("contracts/fixtures/home-v2/{$key}-default.json"));

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR)['theme']['tokens'];
    }

    public function test_staff_opens_the_page_and_sees_it_in_the_sidebar(): void
    {
        $response = $this->actingAs($this->makeStaff())->get('/admin/design-system')->assertOk();

        $this->assertContains('Design system', $this->sidebar($response));
        $response->assertSee('Gap between Home sections');
    }

    public function test_client_cannot_see_or_open_the_page(): void
    {
        $this->actingAs($this->makeClient());

        $this->get('/admin/design-system')->assertForbidden();
        $this->assertNotContains('Design system', $this->sidebar($this->get('/admin/branding')->assertOk()));
        $this->assertFalse(DesignSystem::canAccess());
    }

    public function test_it_loads_the_default_theme_and_switches_to_another(): void
    {
        $grocery = $this->theme('grocery');

        Livewire::actingAs($this->makeStaff())
            ->test(DesignSystem::class)
            ->assertSet('data.theme_id', $this->theme('fashion')->id)
            ->assertSet('data.section_gap', 'md')
            ->assertSet('data.spacing.md', 16)
            ->set('data.theme_id', $grocery->id)
            ->assertSet('data.section_gap', 'xl')
            ->assertSet('data.spacing.md', 12)
            ->assertSet('data.font_weights.heading', 800)
            ->assertSet('data.color_roles.price', 'text_primary');
    }

    public function test_saving_is_served_in_the_theme_of_v1_home(): void
    {
        $grocery = $this->theme('grocery');
        $tenant = Tenant::create(['name' => 'Fresh Mart', 'status' => 'active', 'theme_id' => $grocery->id]);
        $before = $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk();
        $this->assertSame('xl', $before->json('theme.tokens.section_gap'));

        Livewire::actingAs($this->makeStaff())
            ->test(DesignSystem::class, ['theme' => $grocery->id])
            ->set('data.theme_id', $grocery->id)
            ->set('data.spacing.lg', '20')
            ->set('data.section_gap', 'lg')
            ->set('data.font_weights.heading', '700')
            ->set('data.font_weights.price', '900')
            ->set('data.font_weights.button', '600')
            ->set('data.color_roles.selected_tab', 'accent')
            ->set('data.color_roles.price', 'secondary')
            ->set('data.color_roles.button', 'text_primary')
            ->call('save')
            ->assertHasNoErrors();

        $theme = $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json('theme');

        $this->assertSame(['xs' => 4, 'sm' => 8, 'md' => 12, 'lg' => 20, 'xl' => 24], $theme['tokens']['spacing']);
        $this->assertSame('lg', $theme['tokens']['section_gap']);
        $this->assertSame(['heading' => 700, 'price' => 900, 'button' => 600], $theme['tokens']['font_weights']);
        $this->assertSame(['selected_tab' => 'accent', 'price' => 'secondary', 'button' => 'text_primary'], $theme['tokens']['color_roles']);

        // Every other token is kept, in contract order.
        $this->assertSame(array_keys($this->fixtureTokens('grocery')), array_keys($theme['tokens']));
        $this->assertSame($before->json('theme.tokens.elevation'), $theme['tokens']['elevation']);
        $this->assertSame($before->json('theme.tokens.typography'), $theme['tokens']['typography']);
        $this->assertSame([], (new JsonSchemaValidator('https://contracts.yottocode.com/', base_path('contracts')))
            ->validate(json_decode(json_encode($theme), false), 'https://contracts.yottocode.com/themes/v1/theme.schema.json'));

        // Fashion is untouched.
        $this->assertSame($this->fixtureTokens('fashion'), $this->theme('fashion')->tokens);
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidValues(): array
    {
        return [
            'gap not a step' => ['section_gap', 'xxl'],
            'gap empty' => ['section_gap', null],
            'weight not a multiple of 100' => ['font_weights.heading', '450'],
            'weight above 900' => ['font_weights.price', '1000'],
            'weight below 100' => ['font_weights.button', '0'],
            'role not a brand colour' => ['color_roles.price', 'sale'],
            'role a hex value' => ['color_roles.button', '#FF0000'],
            'negative spacing' => ['spacing.sm', '-4'],
            'spacing not a number' => ['spacing.md', 'big'],
            'spacing empty' => ['spacing.xl', null],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_values_are_rejected_and_nothing_is_saved(string $field, mixed $value): void
    {
        $fashion = $this->theme('fashion');
        $tokens = $fashion->tokens;

        Livewire::actingAs($this->makeStaff())
            ->test(DesignSystem::class)
            ->set("data.{$field}", $value)
            ->call('save')
            ->assertHasErrors(["data.{$field}"]);

        $this->assertSame($tokens, $fashion->fresh()->tokens);
    }

    public function test_a_client_cannot_save_through_the_component(): void
    {
        $tokens = $this->theme('fashion')->tokens;

        Livewire::actingAs($this->makeClient())
            ->test(DesignSystem::class)
            ->assertForbidden();

        $this->assertSame($tokens, $this->theme('fashion')->tokens);
    }

    public function test_save_is_refused_once_the_user_is_no_longer_staff(): void
    {
        $staff = $this->makeStaff();
        $tokens = $this->theme('fashion')->tokens;

        $page = Livewire::actingAs($staff)
            ->test(DesignSystem::class)
            ->set('data.section_gap', 'xl');

        $staff->removeRole('super_admin');
        $staff->assignRole('owner');

        $page->call('save')->assertForbidden();

        $this->assertSame($tokens, $this->theme('fashion')->tokens);
    }

    public function test_migration_forgets_the_cached_home_of_the_themes_clients(): void
    {
        $migration = require database_path(self::MIGRATION);
        $grocery = Tenant::create(['name' => 'Fresh Mart', 'status' => 'active', 'theme_id' => $this->theme('grocery')->id]);
        $noTheme = Tenant::create(['name' => 'Legacy', 'status' => 'active']);
        DB::table('tenants')->where('id', $noTheme->id)->update(['theme_id' => null]);

        $migration->down();
        foreach ([$grocery, $noTheme] as $tenant) {
            $home = $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk();
            $this->assertNull($home->json('theme.tokens.section_gap'), 'cached without the keys');
        }

        $migration->up();

        $this->assertSame('xl', $this->getJson('/api/v1/home', ['X-App-Key' => $grocery->app_key])->json('theme.tokens.section_gap'));
        $this->assertSame('md', $this->getJson('/api/v1/home', ['X-App-Key' => $noTheme->app_key])->json('theme.tokens.section_gap'));

        $migration->down();

        $this->assertNull($this->getJson('/api/v1/home', ['X-App-Key' => $grocery->app_key])->json('theme.tokens.section_gap'));
    }

    public function test_migration_fills_defaults_by_theme_keeps_staff_values_and_rolls_back(): void
    {
        $migration = require database_path(self::MIGRATION);
        $other = Theme::create([
            'key' => 'beauty',
            'name' => 'Beauty',
            'tokens' => array_diff_key($this->theme('fashion')->tokens, array_flip(self::DESIGN_KEYS)),
            'image_ratios' => $this->theme('fashion')->image_ratios,
            'allowed_sections' => $this->theme('fashion')->allowed_sections,
            'default_order' => $this->theme('fashion')->default_order,
        ]);

        // Migrated rows equal the contract fixtures (key order included).
        foreach (['fashion', 'grocery'] as $key) {
            $this->assertSame($this->fixtureTokens($key), $this->theme($key)->tokens, $key);
        }

        $migration->down();

        foreach (['fashion', 'grocery'] as $key) {
            $this->assertSame([], array_intersect_key($this->theme($key)->tokens, array_flip(self::DESIGN_KEYS)), $key);
        }

        $migration->up();

        foreach (['fashion', 'grocery'] as $key) {
            $this->assertSame($this->fixtureTokens($key), $this->theme($key)->tokens, $key);
        }

        $this->assertSame('md', $other->fresh()->tokens['section_gap']);
        $this->assertSame(['heading' => 600, 'price' => 600, 'button' => 500], $other->fresh()->tokens['font_weights']);
        $this->assertSame(['selected_tab' => 'accent', 'price' => 'accent', 'button' => 'primary'], $other->fresh()->tokens['color_roles']);

        // A re-run keeps what staff saved.
        $grocery = $this->theme('grocery');
        $tokens = $grocery->tokens;
        $tokens['section_gap'] = 'sm';
        DB::table('themes')->where('id', $grocery->id)->update(['tokens' => json_encode($tokens)]);

        $migration->up();

        $this->assertSame('sm', $grocery->fresh()->tokens['section_gap']);
    }
}
