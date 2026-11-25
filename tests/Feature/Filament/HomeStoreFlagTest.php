<?php

namespace Tests\Feature\Filament;

use App\Livewire\HomeScreenPreview;
use App\Models\HomeTab;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\Exceptions\RateLimitedException;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Commerce\Exceptions\UnavailableException;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeStoreHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card 3.1 QA: only availability errors flag the store down. A rail on a deleted collection
 * or a stale id fails that read only.
 */
class HomeStoreFlagTest extends TestCase
{
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    private FakeCommerceProvider $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPortal();

        $this->store = FakeCommerceProvider::withSampleCatalog();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
        ]);

        $this->actingAs($this->makeClient($this->tenant));
    }

    private static function rail(array $source, string $id = 'sec_rail'): array
    {
        return ['id' => $id, 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => ['source' => $source, 'limit' => 4]];
    }

    private function useTab(array $sections): void
    {
        HomeTab::create([
            'tenant_id' => $this->tenant->id,
            'is_default' => true,
            'name' => 'Default tab',
            'status' => 'active',
            'layout_data' => [],
            'sections' => $sections,
            'sections_source' => HomeTab::SOURCE_V2,
        ]);
    }

    private function homeTypes(): array
    {
        return array_column($this->getJson('/api/v1/home', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('sections'), 'type');
    }

    /**
     * A store whose products() reads throw the given exception.
     */
    private function storeThrowing(\Throwable $exception): FakeCommerceProvider
    {
        $store = FakeCommerceProvider::withSampleCatalog();

        return new class($store, $exception) extends FakeCommerceProvider
        {
            public function __construct(FakeCommerceProvider $sample, private \Throwable $exception)
            {
                parent::__construct(categories: $sample->categories());
                $this->calls = [];
            }

            public function products(ProductQuery $query = new ProductQuery): ProductPage
            {
                $this->calls[] = 'products';

                throw $this->exception;
            }
        };
    }

    public function test_a_rail_on_a_missing_collection_leaves_the_menu_grid_on_home_intact(): void
    {
        $sections = [
            ['id' => 'sec_cats', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'menu']]],
            self::rail(['type' => 'collection', 'value' => 'fake-collection-deleted']),
        ];
        $this->useTab($sections);

        // The editor's preview reads the rail: the collection is gone.
        Livewire::test(HomeScreenPreview::class, ['sections' => $sections])->assertSeeHtml('yc-app-card-placeholder');
        $this->assertContains('products', $this->store->calls);
        $this->assertFalse(HomeStoreHealth::isDown($this->tenant->id));

        $this->assertSame(['shop_by_category', 'product_rail'], $this->homeTypes());
        $this->assertFalse(HomeStoreHealth::isDown($this->tenant->id));
    }

    public function test_the_preview_with_a_stale_rail_does_not_flag_the_store(): void
    {
        $sections = [
            self::rail(['type' => 'collection', 'value' => 'fake-collection-deleted'], 'sec_stale'),
            self::rail(['type' => 'newest'], 'sec_newest'),
        ];

        $preview = Livewire::test(HomeScreenPreview::class, ['sections' => $sections]);
        $preview->assertSeeHtml('yc-app-card-placeholder')->assertSee('Linen Shirt');

        // Each editor round trip reads again; the good rail keeps its products.
        $preview->dispatch(HomeScreenPreview::EVENT, sections: $sections)->assertSee('Linen Shirt');

        $this->assertFalse(HomeStoreHealth::isDown($this->tenant->id));
    }

    public function test_a_failed_read_that_is_not_an_outage_only_empties_that_grid(): void
    {
        $this->store = new class(categories: FakeCommerceProvider::withSampleCatalog()->categories()) extends FakeCommerceProvider
        {
            public function brands(?string $search = null, int $limit = 100): array
            {
                throw new NotFoundException('Brand list not found.');
            }
        };
        $this->useTab([
            ['id' => 'sec_brands', 'type' => 'shop_by_brand', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'brands']]],
            ['id' => 'sec_cats', 'type' => 'shop_by_category', 'version' => 1, 'visible' => true, 'props' => ['items' => [], 'source' => ['type' => 'menu']]],
        ]);

        $this->assertSame(['shop_by_category'], $this->homeTypes());
        $this->assertFalse(HomeStoreHealth::isDown($this->tenant->id));
    }

    public function test_a_real_unavailable_error_still_flags_the_store(): void
    {
        $this->store = $this->storeThrowing(new UnavailableException('Storefront API unreachable.'));

        Livewire::test(HomeScreenPreview::class, ['sections' => [self::rail(['type' => 'newest'])]])
            ->assertSeeHtml('yc-app-card-placeholder');

        $this->assertTrue(HomeStoreHealth::isDown($this->tenant->id));
    }

    public function test_only_availability_errors_count_as_an_outage(): void
    {
        $this->assertTrue(HomeStoreHealth::isOutage(new UnavailableException('down')));
        $this->assertTrue(HomeStoreHealth::isOutage(new RateLimitedException('429')));
        $this->assertTrue(HomeStoreHealth::isOutage(new UnauthorizedException('401')));
        $this->assertTrue(HomeStoreHealth::isOutage(new ConnectionException('cURL error 28: timed out')));
        // Admin API errors arrive wrapped (ShopifyProvider::admin()).
        $this->assertTrue(HomeStoreHealth::isOutage(new CommerceException('failed', 0, new \RuntimeException('connection error', 0, new ConnectionException('timed out')))));

        $this->assertFalse(HomeStoreHealth::isOutage(new NotFoundException('Collection not found.')));
        $this->assertFalse(HomeStoreHealth::isOutage(new CommerceException('GraphQL errors.')));
        $this->assertFalse(HomeStoreHealth::isOutage(new \InvalidArgumentException('bad id')));
    }

    public function test_the_preview_reads_at_most_10_product_rails(): void
    {
        // Different ids per rail, so the cache doesn't answer for the store.
        $sections = array_map(fn (int $i) => self::rail(['type' => 'manual', 'product_ids' => ['fake-product-1', "fake-product-gone-{$i}"]], "sec_rail_{$i}"), range(1, 12));

        $preview = app(HomePreview::class)->build($this->tenant, $sections);

        $this->assertCount(HomePreview::MAX_RAIL_READS, array_filter($this->store->calls, fn (string $call) => $call === 'productsByIds'));
        $this->assertSame(
            [false, false, false, false, false, false, false, false, false, false, true, true],
            array_map(fn (array $section) => $section['data']['placeholder'], $preview['sections']),
        );
    }
}
