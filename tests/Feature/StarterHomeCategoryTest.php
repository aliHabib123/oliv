<?php

namespace Tests\Feature;

use App\Models\AppConfiguration;
use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Home\StarterHome;
use Database\Seeders\StarterPresetSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 8.8: "Start from the template" for one top-level category's Home screen: the client's template drawn
 * for that category (StarterHome::forCategory()).
 */
class StarterHomeCategoryTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(StarterPresetSeeder::class);
        // The sample store: Women (collection fake-collection-women) with a subcategory, All.
        app(CommerceManager::class)->extend('fake', fn () => FakeCommerceProvider::withSampleCatalog());

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake', 'theme_id' => Theme::where('key', 'fashion')->value('id')]);
    }

    private const WOMEN = ['handle' => 'women', 'title' => 'Women', 'gid' => 'fake-collection-women'];

    public function test_the_template_is_drawn_for_the_category(): void
    {
        $sections = app(StarterHome::class)->forCategory($this->tenant, self::WOMEN);

        // The category grid shows the category's subcategories.
        $grid = collect($sections)->firstWhere('type', 'shop_by_category');
        $this->assertSame(['type' => 'menu', 'parent' => 'fake-collection-women'], array_intersect_key($grid['props']['source'], ['type' => 1, 'parent' => 1]));

        // Its first collection row is the category's own products; rows of other collections are left out.
        $rows = collect($sections)->filter(fn (array $section): bool => ($section['props']['source']['type'] ?? null) === 'collection')->values();
        $this->assertCount(1, $rows);
        $this->assertSame('fake-collection-women', $rows[0]['props']['source']['value']);
        $this->assertSame('Women', $rows[0]['props']['title']['en']);
    }

    public function test_the_clients_chosen_template_is_used_else_the_first_of_their_industry(): void
    {
        $templates = Preset::query()->availableFor($this->tenant)->orderBy('id')->get();
        $this->assertGreaterThan(1, $templates->count());

        $this->assertTrue($templates->first()->is(app(StarterHome::class)->templateFor($this->tenant)));

        AppConfiguration::create(['tenant_id' => $this->tenant->id, 'config' => ['onboarding' => ['template' => ['preset_id' => $templates->last()->id]]]]);
        $this->assertTrue($templates->last()->is(app(StarterHome::class)->templateFor($this->tenant)));

        // A template of another industry isn't used for this client.
        $grocery = Preset::query()->where('theme_id', Theme::where('key', 'grocery')->value('id'))->firstOrFail();
        AppConfiguration::where('tenant_id', $this->tenant->id)->update(['config' => json_encode(['onboarding' => ['template' => ['preset_id' => $grocery->id]]])]);
        $this->assertTrue($templates->first()->is(app(StarterHome::class)->templateFor($this->tenant)));
    }
}
