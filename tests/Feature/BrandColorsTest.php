<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\Branding;
use App\Models\AppConfiguration;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\HomePreview;
use App\Services\Home\ThemeBranding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 3.5: the client's primary/secondary colours (portal > Branding) applied over its theme's
 * colours in /v1/home, /v1/app-config and the portal preview, with readable on-colours.
 */
class BrandColorsTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private function tenant(string $theme = 'fashion', ?array $basic = null): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Client '.uniqid(),
            'status' => 'active',
            'theme_id' => Theme::where('key', $theme)->value('id'),
        ]);

        if ($basic !== null) {
            AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['basic' => $basic]]);
        }

        return $tenant;
    }

    private function themeColors(string $key): array
    {
        return Theme::where('key', $key)->first()->tokens['colors'];
    }

    private function homeColors(Tenant $tenant): array
    {
        return $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk()->json('theme.tokens.colors');
    }

    private function appConfigColors(Tenant $tenant): array
    {
        return $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->assertOk()->json('config.theme.colors');
    }

    public static function themes(): array
    {
        return ['fashion' => ['fashion'], 'grocery' => ['grocery']];
    }

    #[DataProvider('themes')]
    public function test_without_brand_colours_the_theme_defaults_stay(string $theme): void
    {
        foreach ([null, ['app_name' => 'Shop'], ['primary_color' => null, 'secondary_color' => '']] as $basic) {
            $tenant = $this->tenant($theme, $basic);

            $this->assertSame($this->themeColors($theme), $this->homeColors($tenant));
            $this->assertSame($this->themeColors($theme), $this->appConfigColors($tenant));
            $this->assertSame($theme, $this->getJson('/api/v1/app-config', ['X-App-Key' => $tenant->app_key])->json('config.theme.key'));
        }
    }

    public function test_fashion_brand_colours_override_primary_secondary_and_accent(): void
    {
        $tenant = $this->tenant('fashion', ['primary_color' => '#0b5fff', 'secondary_color' => '#FFED00']);
        $colors = $this->homeColors($tenant);

        $this->assertSame([
            ...$this->themeColors('fashion'),
            'primary' => '#0B5FFF',
            'on_primary' => '#FFFFFF',
            'secondary' => '#FFED00',
            'on_secondary' => '#000000',
            'accent' => '#FFED00',
        ], $colors);
        $this->assertArrayNotHasKey('app_bar', $colors, 'Fashion has no app_bar; none is added.');
        $this->assertSame($colors, $this->appConfigColors($tenant));
    }

    public function test_grocery_app_bar_follows_primary_and_text_tokens_never_change(): void
    {
        $tenant = $this->tenant('grocery', ['primary_color' => '#FAFAFA', 'secondary_color' => '#7A1FA2']);
        $colors = $this->homeColors($tenant);
        $theme = $this->themeColors('grocery');

        $this->assertSame('#FAFAFA', $colors['primary']);
        $this->assertSame('#000000', $colors['on_primary']);
        $this->assertSame('#FAFAFA', $colors['app_bar']);
        $this->assertSame('#000000', $colors['on_app_bar']);
        $this->assertSame('#7A1FA2', $colors['secondary']);
        $this->assertSame('#FFFFFF', $colors['on_secondary']);
        $this->assertSame('#7A1FA2', $colors['accent']);

        foreach (['background', 'surface', 'on_surface', 'text_primary', 'text_secondary', 'border', 'sale', 'success', 'warning', 'error', 'sale_surface', 'surface_variant', 'info'] as $token) {
            $this->assertSame($theme[$token], $colors[$token], $token);
        }
    }

    public function test_branded_home_still_matches_the_home_schema(): void
    {
        $tenant = $this->tenant('grocery', ['primary_color' => '#123', 'secondary_color' => '#ABCDEF']);
        $response = $this->getJson('/api/v1/home', ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSame('#112233', $response->json('theme.tokens.colors.primary'), '#RGB is expanded');
        $validator = new JsonSchemaValidator(self::BASE_URI, dirname(__DIR__, 2).'/contracts');
        $this->assertSame([], $validator->validate(json_decode($response->getContent()), self::BASE_URI.'home/v2/home.schema.json'));
    }

    public function test_a_brand_colour_equal_to_the_theme_keeps_the_theme_on_colour(): void
    {
        // Grocery's own secondary is yellow with near-black (#1D1D1B) text, not pure black.
        $tenant = $this->tenant('grocery', ['primary_color' => '#1d1d1b', 'secondary_color' => '#ffed00']);

        $this->assertSame($this->themeColors('grocery'), $this->homeColors($tenant));
    }

    public function test_invalid_brand_colours_are_ignored(): void
    {
        foreach (['red', '#12345', '#GGGGGG', 'rgb(0,0,0)', ['#000000'], 12] as $bad) {
            $tenant = $this->tenant('fashion', ['primary_color' => $bad, 'secondary_color' => $bad]);

            $this->assertSame($this->themeColors('fashion'), $this->homeColors($tenant), json_encode($bad));
        }
    }

    public static function backgrounds(): array
    {
        return [
            'black' => ['#000000', '#FFFFFF'],
            'white' => ['#FFFFFF', '#000000'],
            'yellow' => ['#FFED00', '#000000'],
            'navy' => ['#1B2A4A', '#FFFFFF'],
            'mid grey' => ['#777777', '#000000'],
            'red' => ['#D32F2F', '#FFFFFF'],
            'orange' => ['#FF6B00', '#000000'],
            'light blue' => ['#87CEEB', '#000000'],
            'tan (fashion secondary)' => ['#B98B69', '#000000'],
        ];
    }

    #[DataProvider('backgrounds')]
    public function test_on_colour_is_the_more_readable_of_black_and_white(string $background, string $expected): void
    {
        $on = ThemeBranding::onColor($background);
        $other = $on === ThemeBranding::WHITE ? ThemeBranding::BLACK : ThemeBranding::WHITE;

        $this->assertSame($expected, $on);
        $this->assertGreaterThanOrEqual(self::contrast($background, $other), self::contrast($background, $on));
        // The better of black and white reaches WCAG AA (4.5:1) on any colour.
        $this->assertGreaterThanOrEqual(4.5, self::contrast($background, $on));
    }

    private static function contrast(string $a, string $b): float
    {
        [$light, $dark] = [max(ThemeBranding::luminance($a), ThemeBranding::luminance($b)), min(ThemeBranding::luminance($a), ThemeBranding::luminance($b))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    public function test_changing_brand_colours_invalidates_the_cached_home(): void
    {
        $tenant = $this->tenant('fashion', ['app_name' => 'Shop', 'primary_color' => '#0B5FFF']);
        $generation = fn () => Cache::get("home_tab_generation:{$tenant->id}");

        $this->assertSame('#0B5FFF', $this->homeColors($tenant)['primary']);
        $before = $generation();

        $config = AppConfiguration::where('tenant_id', $tenant->id)->first();
        $config->config = ['basic' => ['app_name' => 'Renamed', 'primary_color' => '#0b5fff']];
        $config->save();
        $this->assertSame($before, $generation(), 'Same colours (any case) and other keys keep the cache.');

        $config->config = ['basic' => ['app_name' => 'Renamed', 'primary_color' => '#7A1FA2']];
        $config->save();
        $this->assertNotSame($before, $generation());
        $this->assertSame('#7A1FA2', $this->homeColors($tenant)['primary']);

        $config->config = ['basic' => ['app_name' => 'Renamed']];
        $config->save();
        $this->assertSame($this->themeColors('fashion'), $this->homeColors($tenant), 'Clearing the colour brings the theme default back.');

        $config->config = ['basic' => ['primary_color' => '#7A1FA2']];
        $config->save();
        $this->assertSame('#7A1FA2', $this->homeColors($tenant)['primary']);
        $config->delete();
        $this->assertSame($this->themeColors('fashion'), $this->homeColors($tenant));
    }

    public function test_first_brand_colours_on_a_new_config_row_invalidate_the_cached_home(): void
    {
        $tenant = $this->tenant('fashion');
        $this->assertSame($this->themeColors('fashion'), $this->homeColors($tenant));

        AppConfiguration::create(['tenant_id' => $tenant->id, 'config' => ['basic' => ['secondary_color' => '#7A1FA2']]]);

        $this->assertSame('#7A1FA2', $this->homeColors($tenant)['secondary']);
    }

    public function test_saving_the_branding_page_updates_home_and_the_other_clients_cache_is_untouched(): void
    {
        $this->withoutVite();
        Role::firstOrCreate(['name' => 'owner', 'guard_name' => 'web']);

        $tenant = $this->tenant('grocery', ['app_name' => 'Shop']);
        $other = $this->tenant('grocery', ['app_name' => 'Other']);
        $this->homeColors($tenant);
        $this->homeColors($other);
        $otherGeneration = Cache::get("home_tab_generation:{$other->id}");

        $user = User::create(['tenant_id' => $tenant->id, 'name' => 'Owner', 'email' => 'owner@store.test', 'password' => 'secret']);
        $user->assignRole('owner');
        $this->actingAs($user);

        Livewire::test(Branding::class)
            ->set('data.basic.primary_color', '#0b5fff')
            ->set('data.basic.secondary_color', '#ff6b00')
            ->call('save')
            ->assertHasNoErrors();

        $colors = $this->homeColors($tenant);
        $this->assertSame(['#0B5FFF', '#FFFFFF', '#FF6B00', '#000000', '#0B5FFF'], [$colors['primary'], $colors['on_primary'], $colors['secondary'], $colors['on_secondary'], $colors['app_bar']]);
        $this->assertSame($otherGeneration, Cache::get("home_tab_generation:{$other->id}"));
        $this->assertSame($this->themeColors('grocery'), $this->homeColors($other));
    }

    public function test_portal_preview_uses_the_brand_colours(): void
    {
        $tenant = $this->tenant('fashion', ['primary_color' => '#0B5FFF']);

        $style = app(HomePreview::class)->screen($tenant)['style'];

        $this->assertStringContainsString('--yc-app-primary: #0B5FFF', $style);
        $this->assertStringContainsString('--yc-app-on-primary: #FFFFFF', $style);
        $this->assertStringContainsString('--yc-app-secondary: '.$this->themeColors('fashion')['secondary'], $style);
        $this->assertStringContainsString('--yc-app-primary: '.$this->themeColors('fashion')['primary'], app(HomePreview::class)->themeScreen($tenant->theme)['style'], 'The bare theme preview (onboarding) is unbranded.');
    }
}
