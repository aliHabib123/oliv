<?php

namespace Tests\Feature\Contract;

use App\Enums\HomeLayoutMode;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\TestCase;

/**
 * Card 8.7 (home v2.1): /v1/home serves home_layout, `single` (one Home, no tabs) or `per_category`
 * (a Home per top-level category, tabs at the top). The client's saved choice
 * (tenants.home_layout_mode) wins; until they choose, their industry's default
 * (themes.default_home_layout_mode: Fashion per_category, Grocery single). Card 8.8: while a switch made
 * in the portal waits to be published, the layout shoppers had (tenants.published_home_layout_mode).
 */
class HomeLayoutContractTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const HOME_SCHEMA = self::BASE_URI.'home/v2/home.schema.json';

    private function tenant(string $theme, ?HomeLayoutMode $mode = null): Tenant
    {
        return Tenant::create([
            'name' => 'Client '.uniqid(),
            'status' => 'active',
            'theme_id' => Theme::where('key', $theme)->value('id'),
            'home_layout_mode' => $mode,
        ]);
    }

    private function home(Tenant $tenant, string $query = ''): array
    {
        $response = $this->getJson('/api/v1/home'.$query, ['X-App-Key' => $tenant->app_key])->assertOk();

        $validator = new JsonSchemaValidator(self::BASE_URI, dirname(__DIR__, 3).'/contracts');
        $this->assertSame([], $validator->validate(json_decode($response->getContent(), false), self::HOME_SCHEMA));

        return $response->json();
    }

    public function test_built_in_industries_have_their_default(): void
    {
        $this->assertSame(HomeLayoutMode::PerCategory, Theme::where('key', 'fashion')->first()->default_home_layout_mode);
        $this->assertSame(HomeLayoutMode::Single, Theme::where('key', 'grocery')->first()->default_home_layout_mode);
    }

    public static function cases(): array
    {
        return [
            'fashion, not chosen' => ['fashion', null, 'per_category'],
            'grocery, not chosen' => ['grocery', null, 'single'],
            'fashion, chose single' => ['fashion', HomeLayoutMode::Single, 'single'],
            'fashion, chose per category' => ['fashion', HomeLayoutMode::PerCategory, 'per_category'],
            'grocery, chose per category' => ['grocery', HomeLayoutMode::PerCategory, 'per_category'],
            'grocery, chose single' => ['grocery', HomeLayoutMode::Single, 'single'],
        ];
    }

    #[DataProvider('cases')]
    public function test_home_serves_the_saved_choice_else_the_industry_default(string $theme, ?HomeLayoutMode $mode, string $expected): void
    {
        $this->assertSame($expected, $this->home($this->tenant($theme, $mode))['home_layout']);
    }

    public function test_home_layout_sits_between_version_and_theme(): void
    {
        $this->assertSame(['ok', 'version', 'home_layout', 'theme', 'sections'], array_keys($this->home($this->tenant('grocery'))));
    }

    public function test_every_category_tab_carries_the_same_home_layout(): void
    {
        $tenant = $this->tenant('fashion');
        HomeTab::create(['tenant_id' => $tenant->id, 'is_default' => true, 'name' => 'Default', 'status' => 'active', 'sections' => []]);
        HomeTab::create(['tenant_id' => $tenant->id, 'category_handle' => 'women', 'name' => 'Women', 'status' => 'active', 'sections' => []]);

        foreach (['', '?category=women', '?category=unknown'] as $query) {
            $this->assertSame('per_category', $this->home($tenant, $query)['home_layout'], "query '{$query}'");
        }
    }

    public function test_a_saved_choice_is_served_straight_away(): void
    {
        $tenant = $this->tenant('fashion');
        $this->assertSame('per_category', $this->home($tenant)['home_layout']);

        $tenant->update(['home_layout_mode' => HomeLayoutMode::Single]);
        $this->assertSame('single', $this->home($tenant)['home_layout']);

        $tenant->update(['home_layout_mode' => null]);
        $this->assertSame('per_category', $this->home($tenant)['home_layout'], 'Clearing the choice brings back the industry default');
    }

    public function test_a_switch_waiting_to_be_published_keeps_serving_the_published_layout(): void
    {
        // Card 8.8: a switch made in the portal pins the layout shoppers had until the client publishes.
        $tenant = $this->tenant('fashion', HomeLayoutMode::Single);
        $tenant->forceFill(['published_home_layout_mode' => HomeLayoutMode::PerCategory])->save();

        foreach (['', '?category=women'] as $query) {
            $this->assertSame('per_category', $this->home($tenant, $query)['home_layout'], "query '{$query}'");
        }

        $tenant->forceFill(['published_home_layout_mode' => null])->save();
        $this->assertSame('single', $this->home($tenant)['home_layout'], 'Publishing clears the pin: the choice is served');
    }

    public function test_a_changed_industry_default_reaches_clients_that_have_not_chosen(): void
    {
        $undecided = $this->tenant('grocery');
        $decided = $this->tenant('grocery', HomeLayoutMode::Single);
        $this->assertSame('single', $this->home($undecided)['home_layout']);
        $this->assertSame('single', $this->home($decided)['home_layout']);

        Theme::where('key', 'grocery')->first()->update(['default_home_layout_mode' => HomeLayoutMode::PerCategory]);

        $this->assertSame('per_category', $this->home($undecided)['home_layout']);
        $this->assertSame('single', $this->home($decided)['home_layout']);
    }

    public function test_switching_industry_follows_the_new_default_until_the_client_chooses(): void
    {
        $tenant = $this->tenant('grocery');
        $this->assertSame('single', $this->home($tenant)['home_layout']);

        $tenant->update(['theme_id' => Theme::where('key', 'fashion')->value('id')]);

        $this->assertSame('per_category', $this->home($tenant)['home_layout']);
    }
}
