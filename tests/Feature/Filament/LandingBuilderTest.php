<?php

namespace Tests\Feature\Filament;

use App\Filament\Resources\LandingPages\Pages\EditLandingPage;
use App\Livewire\LandingPagePreview;
use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\Home\HomeStoreHealth;
use App\Services\LandingPages\LandingPagePublisher;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Filament\Concerns\MakesPortalUsers;
use Tests\Support\Commerce\LandingPageStore;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Card 8.9 item 2: the landing page editor on the shared layout. Page settings in one compact panel at the top;
 * the sections in the Home screen's builder (BuildsSections: rows, the eye, Move up / Move down, drag, edit in
 * place, Add section with the gallery); the phone draws the page as the app does, with the client's own
 * products (cached commerce reads, capped) and samples only when the store can't be read.
 */
class LandingBuilderTest extends TestCase
{
    use LandingPageFixtures;
    use MakesPortalUsers;
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-08-20 10:00:00');
        $this->setUpPortal();
        $this->tenant = $this->landingClient('Acme', ['timezone' => 'Asia/Dubai']);
        $this->actingAs($this->makeClient($this->tenant));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private static function rail(string $id, string $title, string $collection = LandingPageStore::BACKPACKS): array
    {
        return ['id' => $id, 'type' => 'product_rail', 'version' => 1, 'visible' => true, 'props' => [
            'title' => ['en' => $title], 'source' => ['type' => 'collection', 'value' => $collection], 'limit' => 6,
        ]];
    }

    private function page(array $sections = [], array $scope = ['categories' => [LandingPageStore::BACKPACKS], 'brands' => []]): LandingPage
    {
        return app(LandingPagePublisher::class)->create($this->tenant, 'winter-sale', [
            'title' => ['en' => 'Winter sale'],
            'banner' => null,
            'sections' => $sections,
            'product_scope' => $scope,
            'starts_at' => null,
            'ends_at' => null,
        ]);
    }

    private function editor(LandingPage $page): Testable
    {
        return Livewire::test(EditLandingPage::class, ['record' => $page->id]);
    }

    private function key(Testable $editor, string $sectionId): string
    {
        foreach ($editor->get('data.sections') as $key => $item) {
            if (($item['data']['id'] ?? null) === $sectionId) {
                return $key;
            }
        }

        $this->fail("No section {$sectionId} in the editor");
    }

    /** @return list<string> section ids of the saved draft */
    private static function draftIds(LandingPage $page): array
    {
        return array_column($page->fresh()->editorContent()['sections'], 'id');
    }

    private static function sectionAction(string $name, array $arguments): TestAction
    {
        return TestAction::make($name)->schemaComponent('sections', 'form')->arguments($arguments);
    }

    // ---------- Page ----------

    public function test_the_editor_loads_with_page_settings_on_top_and_the_section_rows(): void
    {
        $page = $this->page([self::rail('sec_a', 'Backpacks')]);

        $html = $this->get("/admin/landing-pages/{$page->id}/edit")->assertOk()->getContent();

        preg_match_all('/fi-section-header-heading[^>]*>\s*([^<]+?)\s*</', $html, $headings);
        $this->assertSame(['Page settings', 'Banner', 'Sections', 'Products'], $headings[1]);
        // Title, link and dates in the panel at the top, before the banner.
        $at = 0;
        foreach (['Page settings', 'Title', 'Link', 'Starts', 'Ends', 'Banner'] as $label) {
            $found = strpos($html, $label, $at);
            $this->assertNotFalse($found, "{$label} after the one before");
            $at = $found;
        }
        $this->assertStringContainsString('data-section-row="product_rail"', $html);
        $this->assertMatchesRegularExpression('/yc-section-row-name">Product row<\/span><span class="yc-section-row-summary">Backpacks · Products from a collection<\/span>/', $html);
        $this->assertStringContainsString('data-section-eye', $html);
        $this->assertStringContainsString('data-add-section', $html);
        $this->assertStringContainsString('data-yc-editor', $html);
    }

    public function test_link_and_dates_explain_themselves_in_visible_text(): void
    {
        $html = $this->get('/admin/landing-pages/'.$this->page()->id.'/edit')->assertOk()->getContent();

        // QA 8.9: under the fields, not in hover-only tips, so keyboard and screen-reader users get them.
        $this->assertMatchesRegularExpression('/class="fi-sc-text"\s*>\s*Lowercase letters, numbers and dashes. Links and notifications use it.\s*</', $html);
        $this->assertMatchesRegularExpression('/data-landing-dates-note[^>]*>\s*Optional: shoppers can open the page only between these times. Times are in Dubai/', $html);
        $this->assertStringNotContainsString('heroicon-m-information-circle', substr($html, strpos($html, 'Page settings'), (int) strpos($html, 'Banner', strpos($html, 'Page settings')) - strpos($html, 'Page settings')));
    }

    public function test_staff_are_sent_to_clients(): void
    {
        $page = $this->page();
        $this->actingAs($this->makeStaff());

        $this->get("/admin/landing-pages/{$page->id}/edit")->assertRedirect('/admin/clients');
    }

    public function test_page_settings_still_save(): void
    {
        $page = $this->page();

        $this->editor($page)
            ->set('data.title.en', 'Winter deals')
            ->set('data.ends_at', '2026-09-01 20:00')
            ->call('save')
            ->assertHasNoErrors();

        $content = $page->fresh()->editorContent();
        $this->assertSame('Winter deals', $content['title']['en']);
        $this->assertSame('2026-09-01T16:00:00Z', $content['ends_at'], 'typed in the client’s time zone, saved in UTC');
    }

    // ---------- Builder (shared with the Home screen) ----------

    public function test_adding_from_the_gallery_puts_the_section_at_the_end_and_it_saves(): void
    {
        $page = $this->page([self::rail('sec_a', 'Backpacks')]);

        $editor = $this->editor($page)
            ->mountAction('addSection')
            ->assertMountedActionModalSee(['Add a section', 'Banners', 'Products', 'Promo banner', 'Product row'])
            // Landing pages have no hero or announcement bar.
            ->assertMountedActionModalDontSee(['Hero banner', 'Announcement bar'])
            ->callMountedAction(['type' => 'product_rail'])
            ->assertDispatched('yc-section-added');

        $this->assertSame(['product_rail', 'product_rail'], array_column(array_values($editor->get('data.sections')), 'type'));

        $key = array_key_last($editor->get('data.sections'));
        $editor->set("data.sections.{$key}.data.props.title.en", 'More')
            ->set("data.sections.{$key}.data.props.source", ['type' => 'newest'])
            ->call('save')
            ->assertHasNoErrors();

        $this->assertCount(2, $page->fresh()->editorContent()['sections']);
    }

    public function test_an_empty_page_offers_add_section(): void
    {
        $page = $this->page();

        $this->editor($page)
            ->assertSee('No sections yet. Add banners, product rows or category tiles under the banner.')
            ->assertSeeHtml('data-add-section')
            ->callAction('addSection', arguments: ['type' => 'promo_banner'])
            ->assertSet('data.sections', fn (array $items): bool => array_column(array_values($items), 'type') === ['promo_banner']);
    }

    public function test_a_full_page_refuses_another_section(): void
    {
        $page = $this->page(array_map(fn (int $n): array => self::rail("sec_{$n}", "Row {$n}"), range(1, 6)));

        $editor = $this->editor($page)
            ->assertSee('This page has as many sections as it can hold (6).')
            ->assertDontSeeHtml('data-add-section')
            ->callAction('addSection', arguments: ['type' => 'product_rail'])
            ->assertNotified('Couldn’t add that section');

        $this->assertCount(6, $editor->get('data.sections'));
    }

    public function test_reordering_by_drag_and_by_move_buttons_is_saved(): void
    {
        $page = $this->page([self::rail('sec_a', 'A'), self::rail('sec_b', 'B'), self::rail('sec_c', 'C')]);
        $editor = $this->editor($page);
        [$a, $b, $c] = [$this->key($editor, 'sec_a'), $this->key($editor, 'sec_b'), $this->key($editor, 'sec_c')];

        $editor->callAction(self::sectionAction('reorder', ['items' => [$c, $a, $b]]))
            ->assertSet('previewContent', fn (array $content): bool => array_column($content['sections'], 'id') === ['sec_c', 'sec_a', 'sec_b'])
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame(['sec_c', 'sec_a', 'sec_b'], self::draftIds($page));

        $editor->callAction(self::sectionAction('moveSectionUp', ['item' => $b]))
            ->callAction(self::sectionAction('moveSectionDown', ['item' => $c]))
            ->call('save')
            ->assertHasNoErrors();
        // [c, a, b] → b up → [c, b, a] → c down → [b, c, a].
        $this->assertSame(['sec_b', 'sec_c', 'sec_a'], self::draftIds($page));
    }

    public function test_the_eye_hides_a_section_from_shoppers(): void
    {
        $page = $this->page([self::rail('sec_a', 'A'), self::rail('sec_b', 'B')]);
        $editor = $this->editor($page);
        $a = $this->key($editor, 'sec_a');

        $editor->callAction(self::sectionAction('toggleVisible', ['item' => $a]))
            ->assertSet("data.sections.{$a}.data.visible", false)
            ->assertSeeHtml('yc-section-row-hidden')
            ->assertSet('previewContent', fn (array $content): bool => $content['sections'][0]['visible'] === false)
            ->call('publish')
            ->assertHasNoErrors();

        $this->assertSame([false, true], array_column($page->fresh()->sections, 'visible'));

        // Shoppers don't get the hidden section.
        $served = $this->getJson('/api/v1/landing-pages/winter-sale', ['X-App-Key' => $this->tenant->app_key])->assertOk()->json('sections');
        $this->assertSame(['sec_b'], array_column($served, 'id'));
    }

    public function test_editing_a_section_in_place_updates_its_row_and_the_phone(): void
    {
        $page = $this->page([self::rail('sec_a', 'Backpacks')]);
        $editor = $this->editor($page);
        $a = $this->key($editor, 'sec_a');

        $editor->set("data.sections.{$a}.data.props.title.en", 'Best sellers')
            ->assertSeeHtml('<span class="yc-section-row-summary">Best sellers · Products from a collection</span>')
            ->assertSet('previewContent', fn (array $content): bool => $content['sections'][0]['props']['title']['en'] === 'Best sellers');
    }

    // ---------- Phone ----------

    public function test_the_phone_shows_the_pages_own_products_drawn_like_the_app(): void
    {
        $preview = Livewire::test(LandingPagePreview::class, ['content' => [
            'title' => ['en' => 'Winter sale'],
            'product_scope' => ['categories' => [LandingPageStore::BACKPACKS], 'brands' => ['Atelier Noor']],
        ]]);

        $preview->assertSeeHtml('data-products-from="scope"')
            ->assertSee(['Canvas backpack', 'Mini backpack', 'AED 189.00'])
            ->assertDontSee(['Leather backpack', 'Sample product'])
            // App bar with the back arrow, the chip rows (none picked as the page opens), the app's card.
            ->assertSeeHtml(['yc-landing-back', 'data-chip-row="categories"', 'data-chip-row="brands"', 'yc-landing-heart'])
            ->assertDontSeeHtml('yc-landing-chip-on');
        $this->assertSame(2, substr_count($preview->html(), 'data-landing-product'));

        // At most PRODUCTS products are read and drawn.
        foreach (LandingPageStore::$queries as $query) {
            $this->assertLessThanOrEqual(LandingPagePreview::PRODUCTS, $query->first);
        }
    }

    public function test_before_a_scope_is_picked_the_phone_shows_the_stores_newest_products(): void
    {
        $html = Livewire::test(LandingPagePreview::class, ['content' => ['title' => ['en' => 'New']]])
            ->assertSeeHtml('data-products-from="newest"')
            ->assertSee('Your newest products, until you pick categories or brands for this page.')
            ->assertDontSee('Sample product')
            ->html();

        $this->assertSame(LandingPagePreview::PRODUCTS, substr_count($html, 'data-landing-product'));
    }

    public function test_samples_only_when_the_store_cant_be_read(): void
    {
        HomeStoreHealth::markDown($this->tenant->id, 'test outage');

        Livewire::test(LandingPagePreview::class, ['content' => ['product_scope' => ['categories' => [LandingPageStore::BACKPACKS], 'brands' => []]]])
            ->assertSeeHtml('data-products-from="samples"')
            ->assertSee(['Linen wrap dress', 'Sample products: your store’s products can’t be loaded right now.'])
            ->assertDontSee('Canvas backpack');
    }

    public function test_a_scope_without_products_shows_the_apps_empty_message(): void
    {
        Livewire::test(LandingPagePreview::class, ['content' => ['product_scope' => ['categories' => [], 'brands' => ['Nobody makes this']]]])
            ->assertSeeHtml('data-products-from="none"')
            ->assertSee(['No products here yet', 'Check back soon.'])
            ->assertDontSeeHtml('data-landing-product');
    }

    public function test_queries_and_drawn_products_stay_flat_however_big_the_page(): void
    {
        $small = ['title' => ['en' => 'Small'], 'sections' => [self::rail('sec_1', 'One')], 'product_scope' => ['categories' => [LandingPageStore::BACKPACKS], 'brands' => []]];
        $big = [
            'title' => ['en' => 'Big'],
            'sections' => array_map(fn (int $n): array => self::rail("sec_{$n}", "Row {$n}", $n % 2 ? LandingPageStore::BACKPACKS : LandingPageStore::SHOES), range(1, 6)),
            'product_scope' => ['categories' => [LandingPageStore::BACKPACKS, LandingPageStore::SHOES, LandingPageStore::UNIFORMS], 'brands' => ['Atelier Noor', 'Sahara Studio']],
        ];

        $count = function (array $content): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $html = Livewire::test(LandingPagePreview::class, ['content' => $content])->html();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return [$queries, substr_count($html, 'data-landing-product')];
        };

        // Per-client caches (e.g. the client's countries, card 9.3) are filled by the first draw.
        $count($small);
        [$smallQueries] = $count($small);
        [$bigQueries, $bigProducts] = $count($big);

        $this->assertSame($smallQueries, $bigQueries, 'database queries don’t grow with sections or products');
        $this->assertLessThanOrEqual(LandingPagePreview::PRODUCTS, $bigProducts);
    }
}
