<?php

namespace Tests\Feature\Contract;

use App\Models\Tenant;
use App\Services\Commerce\Contracts\CommerceProvider;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\Support\JsonSchemaValidator;
use Tests\Support\LandingPageFixtures;
use Tests\TestCase;

/**
 * Validates the landing pages contract (contracts/landing-pages/v1, card 3.21), the catalog product
 * card and product page it reuses (contracts/catalog/v1/product*.schema.json), the landing_page link
 * type, and every fixture in contracts/fixtures/landing-pages-v1, which the mobile app is also tested against.
 *
 * Fixture naming: fixtures/landing-pages-v1/<schema>[.<case>].json is a response checked against
 * landing-pages/v1/<schema>.schema.json; fixtures/landing-pages-v1/requests/<schema>[.<case>].json is a
 * query string (as an object) checked against landing-pages/v1/requests/<schema>.schema.json.
 * The served-response tests store each page fixture through the portal's publisher and check that
 * the API answers it exactly.
 */
class LandingPagesV1ContractTest extends TestCase
{
    use LandingPageFixtures;
    use RefreshDatabase;

    private const BASE_URI = 'https://contracts.yottocode.com/';

    private const PAGE_SCHEMA = self::BASE_URI.'landing-pages/v1/landing_page.schema.json';

    private const PRODUCTS_SCHEMA = self::BASE_URI.'landing-pages/v1/products.schema.json';

    private const PRODUCT_PAGE_SCHEMA = self::BASE_URI.'catalog/v1/product_page.schema.json';

    private const ERROR_SCHEMA = self::BASE_URI.'landing-pages/v1/error.schema.json';

    private const HOME_SCHEMA = self::BASE_URI.'home/v2/home.schema.json';

    /** Home section types a landing page may use as widgets (no announcement_bar, no hero). */
    private const SECTION_TYPES = [
        'shop_by_category', 'shop_by_brand', 'product_rail', 'promo_banner', 'banner_pair', 'tile_rail', 'banner_grid',
    ];

    private JsonSchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new JsonSchemaValidator(self::BASE_URI, self::contractsDir());
    }

    private static function contractsDir(): string
    {
        return dirname(__DIR__, 3).'/contracts';
    }

    private static function read(string $relative): mixed
    {
        return json_decode(file_get_contents(self::contractsDir().'/'.$relative), false, 512, JSON_THROW_ON_ERROR);
    }

    private static function schemaFor(string $fixture): string
    {
        $isRequest = str_starts_with($fixture, 'fixtures/landing-pages-v1/requests/');
        $name = explode('.', basename($fixture))[0];

        return self::BASE_URI.'landing-pages/v1/'.($isRequest ? 'requests/' : '').$name.'.schema.json';
    }

    public static function schemas(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/landing-pages/v1/*.schema.json'),
            glob(self::contractsDir().'/landing-pages/v1/requests/*.schema.json'),
            glob(self::contractsDir().'/catalog/v1/product*.schema.json'),
            [self::contractsDir().'/sections/v1/common.schema.json'],
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [self::BASE_URI.$rel]])
            ->all();
    }

    public static function fixtures(): array
    {
        $files = array_merge(
            glob(self::contractsDir().'/fixtures/landing-pages-v1/*.json'),
            glob(self::contractsDir().'/fixtures/landing-pages-v1/requests/*.json'),
        );

        return collect($files)
            ->mapWithKeys(fn ($f) => [$rel = substr($f, strlen(self::contractsDir()) + 1) => [$rel]])
            ->all();
    }

    public static function pageFixtures(): array
    {
        return collect(glob(self::contractsDir().'/fixtures/landing-pages-v1/landing_page.*.json'))
            ->mapWithKeys(fn ($f) => [basename($f) => ['fixtures/landing-pages-v1/'.basename($f)]])
            ->all();
    }

    #[DataProvider('schemas')]
    public function test_schema_id_matches_path_and_uses_only_supported_keywords(string $uri): void
    {
        $this->assertSame($uri, $this->validator->load($uri)->{'$id'});
        $this->assertSame([], $this->validator->unsupportedKeywords($uri));
    }

    public function test_required_fixtures_exist(): void
    {
        foreach ([
            'landing_page.back-to-school', 'landing_page.brands-sale', 'products.filtered', 'error.not-found',
            'error.validation-filter', 'requests/products.filtered', 'requests/products.next-page',
        ] as $case) {
            $this->assertFileExists(self::contractsDir()."/fixtures/landing-pages-v1/{$case}.json");
        }
    }

    #[DataProvider('fixtures')]
    public function test_fixture_matches_its_schema(string $relative): void
    {
        $this->assertSame([], $this->validator->validate(self::read($relative), self::schemaFor($relative)));
    }

    #[DataProvider('pageFixtures')]
    public function test_page_fixture_is_consistent(string $relative): void
    {
        $page = self::read($relative);
        $this->assertSame($page->handle, explode('.', basename($relative, '.json'))[1], 'Page fixtures are named landing_page.<handle>.json');

        $ids = array_map(fn ($s) => $s->id, $page->sections);
        $this->assertSame($ids, array_values(array_unique($ids)), 'Section ids are unique');
        $this->assertSame([], array_diff(array_map(fn ($s) => $s->type, $page->sections), self::SECTION_TYPES), 'Only known section types');

        // The page uses the home's theme: every ratio must exist in both sample themes.
        foreach (['fashion-default', 'grocery-default'] as $home) {
            $ratios = array_keys(get_object_vars(self::read("fixtures/home-v2/{$home}.json")->theme->image_ratios));
            foreach ($this->imageRatios($page) as $ratio) {
                $this->assertContains($ratio, $ratios, "Ratio '{$ratio}' is defined by the {$home} theme");
            }
        }

        $this->assertLessThanOrEqual(6, count($page->sections));
        $this->assertNotSame([], array_merge($page->products->filters->categories, $page->products->filters->brands), 'A page picks categories and/or brands');
    }

    public function test_back_to_school_is_the_full_bilingual_page(): void
    {
        $page = self::read('fixtures/landing-pages-v1/landing_page.back-to-school.json');

        $this->assertNotSame([], $page->products->filters->categories);
        $this->assertNotSame([], $page->products->filters->brands);
        $this->assertObjectHasProperty('cta', $page->banner);
        $this->assertNotNull($page->starts_at);
        $this->assertNotNull($page->ends_at);
        $this->assertContains('shop_by_category', array_map(fn ($s) => $s->type, $page->sections));

        $texts = [];
        $walk = function (mixed $node) use (&$walk, &$texts): void {
            if ($node instanceof stdClass) {
                if (isset($node->en) && is_string($node->en)) {
                    $texts[] = $node;
                }
                array_map($walk, get_object_vars($node));
            } elseif (is_array($node)) {
                array_map($walk, $node);
            }
        };
        $walk($page);
        $this->assertNotEmpty($texts);
        $translated = array_filter($texts, fn ($t) => isset($t->ar));
        $this->assertGreaterThan(count($texts) / 2, count($translated), 'Most texts carry en and ar');
    }

    public function test_brands_sale_is_scoped_by_brands_only(): void
    {
        $page = self::read('fixtures/landing-pages-v1/landing_page.brands-sale.json');

        $this->assertSame([], $page->products->filters->categories);
        $this->assertNotSame([], $page->products->filters->brands);
        $this->assertNull($page->starts_at);
    }

    public function test_products_fixture_answers_its_request(): void
    {
        $request = self::read('fixtures/landing-pages-v1/requests/products.filtered.json');
        $next = self::read('fixtures/landing-pages-v1/requests/products.next-page.json');
        $response = self::read('fixtures/landing-pages-v1/products.filtered.json');
        $page = self::read('fixtures/landing-pages-v1/landing_page.back-to-school.json');

        $this->assertContains($request->category, array_map(fn ($c) => $c->id, $page->products->filters->categories));
        $this->assertContains($request->brand, array_map(fn ($b) => $b->id, $page->products->filters->brands));

        $this->assertLessThanOrEqual($request->first, count($response->data));
        foreach ($response->data as $product) {
            $this->assertSame($request->brand, $product->brand_id);
            $this->assertContains($request->category, $product->collection_ids);
        }
        $prices = array_map(fn ($p) => $p->min_price->amount, $response->data);
        $sorted = $prices;
        sort($sorted);
        $this->assertSame($sorted, $prices, 'sort=price_asc');

        $this->assertTrue($response->page->has_next_page);
        $this->assertSame($response->page->end_cursor, $next->after);
        $this->assertEquals((object) array_diff_key((array) $next, ['after' => true]), $request, 'The next page repeats the same filters');

        // The landing products answer is exactly a catalog product page.
        $this->assertSame([], $this->validator->validate($response, self::PRODUCT_PAGE_SCHEMA));
    }

    public function test_error_fixtures_cover_not_found_and_a_filter_outside_the_page(): void
    {
        $this->assertSame('not_found', self::read('fixtures/landing-pages-v1/error.not-found.json')->error);
        $this->assertObjectHasProperty('brand', self::read('fixtures/landing-pages-v1/error.validation-filter.json')->errors);
    }

    public function test_home_fixture_links_to_a_landing_page(): void
    {
        $home = self::read('fixtures/home-v2/fashion-default.json');
        $links = [];
        $walk = function (mixed $node) use (&$walk, &$links): void {
            if ($node instanceof stdClass) {
                if (isset($node->type, $node->value) && $node->type === 'landing_page') {
                    $links[] = $node->value;
                }
                array_map($walk, get_object_vars($node));
            } elseif (is_array($node)) {
                array_map($walk, $node);
            }
        };
        $walk($home->sections);

        $this->assertContains('back-to-school', $links);
        $this->assertSame([], $this->validator->validate($home, self::HOME_SCHEMA));
        $this->assertSame('landing_page', collect(self::read('fixtures/sections-v1/hero.json')->props->slides)->last()->link->type);
    }

    /**
     * The catalog product page schema was written from what /v1/catalog/products already serves;
     * keep it honest against the real serialization.
     */
    public function test_catalog_products_response_matches_the_product_page_schema(): void
    {
        $this->app->instance(CommerceProvider::class, FakeCommerceProvider::withSampleCatalog());
        $tenant = Tenant::create(['name' => 'Acme', 'status' => 'active']);

        $response = $this->getJson('/api/v1/catalog/products?first=2', ['X-App-Key' => $tenant->app_key])->assertOk();
        $this->assertSame([], $this->validator->validate(json_decode($response->getContent()), self::PRODUCT_PAGE_SCHEMA));

        $product = $this->getJson('/api/v1/catalog/product?id=fake-product-1', ['X-App-Key' => $tenant->app_key])->assertOk();
        $this->assertSame([], $this->validator->validate(json_decode($product->getContent())->data, self::BASE_URI.'catalog/v1/product.schema.json'));
    }

    #[DataProvider('pageFixtures')]
    public function test_served_page_is_its_fixture(string $relative): void
    {
        $this->travelTo('2026-09-01 12:00:00');
        $tenant = $this->landingClient();
        $fixture = json_decode(file_get_contents(self::contractsDir().'/'.$relative), true);
        $this->publishedFixture($tenant, basename($relative, '.json'));

        $response = $this->getJson("/api/v1/landing-pages/{$fixture['handle']}", ['X-App-Key' => $tenant->app_key])->assertOk();

        $this->assertSame([], $this->validator->validate(json_decode($response->getContent()), self::PAGE_SCHEMA));
        $this->assertEquals($fixture, $response->json());
    }

    public function test_served_products_and_errors_match_their_schemas(): void
    {
        $this->travelTo('2026-09-01 12:00:00');
        $tenant = $this->landingClient();
        $this->publishedFixture($tenant, 'landing_page.back-to-school');
        $headers = ['X-App-Key' => $tenant->app_key];
        $query = http_build_query((array) self::read('fixtures/landing-pages-v1/requests/products.filtered.json'));

        $products = $this->getJson("/api/v1/landing-pages/back-to-school/products?{$query}", $headers)->assertOk();
        $this->assertSame([], $this->validator->validate(json_decode($products->getContent()), self::PRODUCTS_SCHEMA));
        $this->assertNotSame([], $products->json('data'));

        $next = $this->getJson("/api/v1/landing-pages/back-to-school/products?{$query}&after=".urlencode($products->json('page.end_cursor')), $headers)->assertOk();
        $this->assertSame([], $this->validator->validate(json_decode($next->getContent()), self::PRODUCTS_SCHEMA));

        $notFound = $this->getJson('/api/v1/landing-pages/school-sale', $headers)->assertNotFound();
        $this->assertSame([], $this->validator->validate(json_decode($notFound->getContent()), self::ERROR_SCHEMA));
        $this->assertSame(self::read('fixtures/landing-pages-v1/error.not-found.json')->message, $notFound->json('message'));

        $invalid = $this->getJson('/api/v1/landing-pages/back-to-school/products?brand=Maison%20Lina', $headers)->assertUnprocessable();
        $this->assertSame([], $this->validator->validate(json_decode($invalid->getContent()), self::ERROR_SCHEMA));
        $this->assertSame(self::read('fixtures/landing-pages-v1/error.validation-filter.json')->errors->brand, $invalid->json('errors.brand'));
    }

    public static function brokenPages(): array
    {
        return [
            'handle with capitals' => [function (stdClass $p) {
                $p->handle = 'Back-To-School';
            }, 'does not match'],
            'handle with a slash' => [function (stdClass $p) {
                $p->handle = 'events/back-to-school';
            }, 'does not match'],
            'title as plain string' => [function (stdClass $p) {
                $p->title = 'Back to school';
            }, 'expected object'],
            'untranslated text as null' => [function (stdClass $p) {
                $p->banner->title->ar = null;
            }, 'expected string'],
            'banner without image' => [function (stdClass $p) {
                unset($p->banner->image);
            }, "missing required 'image'"],
            'banner image with relative url' => [function (stdClass $p) {
                $p->banner->image->url = '/storage/landing/a.jpg';
            }, 'does not match'],
            'cta without link' => [function (stdClass $p) {
                unset($p->banner->cta->link);
            }, "missing required 'link'"],
            'cta without label' => [function (stdClass $p) {
                unset($p->banner->cta->label);
            }, "missing required 'label'"],
            'landing page link with a bad handle' => [function (stdClass $p) {
                $p->banner->cta->link = (object) ['type' => 'landing_page', 'value' => 'Back to school'];
            }, 'does not match'],
            'unknown prop on a widget' => [function (stdClass $p) {
                $p->sections[0]->props->background_color = '#000000';
            }, "unexpected property 'background_color'"],
            'widget missing visible' => [function (stdClass $p) {
                unset($p->sections[0]->visible);
            }, "missing required 'visible'"],
            'scope served' => [function (stdClass $p) {
                $p->products->scope = (object) ['categories' => [], 'brands' => ['Atelier Noor']];
            }, "unexpected property 'scope'"],
            'filters missing brands' => [function (stdClass $p) {
                unset($p->products->filters->brands);
            }, "missing required 'brands'"],
            'banner image at another ratio' => [function (stdClass $p) {
                $p->banner->image->ratio = 'hero';
            }, 'must equal "banner"'],
            'hero as a widget' => [function (stdClass $p) {
                $p->sections[] = (object) ['id' => 'lp_hero', 'type' => 'hero', 'version' => 1, 'visible' => true, 'props' => (object) ['slides' => []]];
            }, "must not match 'not'"],
            'announcement bar as a widget' => [function (stdClass $p) {
                $p->sections[] = (object) ['id' => 'lp_bar', 'type' => 'announcement_bar', 'version' => 1, 'visible' => true, 'props' => (object) []];
            }, "must not match 'not'"],
            'more than six widgets' => [function (stdClass $p) {
                foreach (range(1, 4) as $i) {
                    $copy = json_decode(json_encode($p->sections[2]));
                    $copy->id = "lp_promo_{$i}";
                    $p->sections[] = $copy;
                }
            }, 'allows at most 6 items'],
            'category chip without title' => [function (stdClass $p) {
                unset($p->products->filters->categories[0]->title);
            }, "missing required 'title'"],
            'brand chip without id' => [function (stdClass $p) {
                unset($p->products->filters->brands[0]->id);
            }, "missing required 'id'"],
            'brand chip name localized' => [function (stdClass $p) {
                $p->products->filters->brands[0]->name = (object) ['en' => 'Atelier Noor'];
            }, 'expected string'],
            'ends_at not in UTC' => [function (stdClass $p) {
                $p->ends_at = '2026-09-15T23:59:59+04:00';
            }, 'ends_at: matches none of anyOf'],
            'starts_at missing' => [function (stdClass $p) {
                unset($p->starts_at);
            }, "missing required 'starts_at'"],
            'theme embedded' => [function (stdClass $p) {
                $p->theme = new stdClass;
            }, "unexpected property 'theme'"],
        ];
    }

    #[DataProvider('brokenPages')]
    public function test_page_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $this->assertRejected('fixtures/landing-pages-v1/landing_page.back-to-school.json', self::PAGE_SCHEMA, $break, $expectedError);
    }

    public function test_a_page_without_banner_or_widgets_is_valid(): void
    {
        $page = self::read('fixtures/landing-pages-v1/landing_page.brands-sale.json');
        $page->banner = null;

        $this->assertSame([], $this->validator->validate($page, self::PAGE_SCHEMA));
    }

    public function test_an_unknown_widget_type_is_valid_and_left_to_the_app_to_skip(): void
    {
        $page = self::read('fixtures/landing-pages-v1/landing_page.back-to-school.json');
        $page->sections[] = (object) ['id' => 'lp_future', 'type' => 'countdown_strip', 'version' => 1, 'visible' => true, 'props' => (object) ['anything' => 1]];

        $this->assertSame([], $this->validator->validate($page, self::PAGE_SCHEMA));
    }

    public static function brokenProducts(): array
    {
        return [
            'facets on a landing page' => [function (stdClass $r) {
                $r->facets = [(object) ['id' => 'brand', 'label' => 'Brand', 'type' => 'list', 'values' => []]];
            }, 'allows at most 0 items'],
            'missing page info' => [function (stdClass $r) {
                unset($r->page);
            }, "missing required 'page'"],
            'cursor under another name' => [function (stdClass $r) {
                $r->page->next_cursor = $r->page->end_cursor;
            }, "unexpected property 'next_cursor'"],
            'price as decimal string' => [function (stdClass $r) {
                $r->data[0]->variants[0]->price->amount = '189.00';
            }, 'expected integer'],
            'product without variants key' => [function (stdClass $r) {
                unset($r->data[0]->variants);
            }, "missing required 'variants'"],
            'product title localized' => [function (stdClass $r) {
                $r->data[0]->title = (object) ['en' => 'Canvas backpack'];
            }, 'expected string'],
            'variant options as a list' => [function (stdClass $r) {
                $r->data[0]->variants[0]->options = ['S'];
            }, 'expected object'],
        ];
    }

    #[DataProvider('brokenProducts')]
    public function test_products_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $this->assertRejected('fixtures/landing-pages-v1/products.filtered.json', self::PRODUCTS_SCHEMA, $break, $expectedError);
    }

    public static function brokenRequests(): array
    {
        return [
            'several brands' => [function (stdClass $q) {
                $q->brand = ['Atelier Noor', 'Sahara Studio'];
            }, 'expected string'],
            'cursor instead of after' => [function (stdClass $q) {
                $q->cursor = 'abc';
            }, "unexpected property 'cursor'"],
            'unknown sort' => [function (stdClass $q) {
                $q->sort = 'popular';
            }, 'must be one of'],
            'first above 100' => [function (stdClass $q) {
                $q->first = 101;
            }, 'above maximum 100'],
        ];
    }

    #[DataProvider('brokenRequests')]
    public function test_products_request_schema_rejects_broken_query(Closure $break, string $expectedError): void
    {
        $this->assertRejected('fixtures/landing-pages-v1/requests/products.filtered.json', self::BASE_URI.'landing-pages/v1/requests/products.schema.json', $break, $expectedError);
    }

    public static function brokenErrors(): array
    {
        return [
            'unknown code' => [function (stdClass $e) {
                $e->error = 'page_expired';
            }, 'must be one of'],
            'human error text' => [function (stdClass $e) {
                $e->error = 'Page not found';
            }, 'does not match'],
            'missing message' => [function (stdClass $e) {
                unset($e->message);
            }, "missing required 'message'"],
            'ok true' => [function (stdClass $e) {
                $e->ok = true;
            }, 'must equal false'],
        ];
    }

    #[DataProvider('brokenErrors')]
    public function test_error_schema_rejects_broken_payload(Closure $break, string $expectedError): void
    {
        $this->assertRejected('fixtures/landing-pages-v1/error.not-found.json', self::ERROR_SCHEMA, $break, $expectedError);
    }

    public function test_home_schema_rejects_a_landing_page_link_with_a_bad_handle(): void
    {
        $break = function (stdClass $home) {
            collect($home->sections)->firstWhere('type', 'hero')->props->slides[2]->link->value = 'https://shop.example.com/back-to-school';
        };

        $this->assertRejected('fixtures/home-v2/fashion-default.json', self::HOME_SCHEMA, $break, 'does not match');
    }

    private function assertRejected(string $fixture, string $schema, Closure $break, string $expectedError): void
    {
        $payload = self::read($fixture);
        $this->assertSame([], $this->validator->validate($payload, $schema));
        $break($payload);

        $errors = $this->validator->validate($payload, $schema);

        $this->assertNotSame([], $errors);
        $this->assertTrue(
            collect($errors)->contains(fn ($e) => str_contains($e, $expectedError)),
            "Expected an error containing \"{$expectedError}\", got:\n".implode("\n", $errors)
        );
    }

    /**
     * @return list<string>
     */
    private function imageRatios(stdClass $page): array
    {
        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if ($node instanceof stdClass) {
                if (isset($node->url, $node->ratio) && is_string($node->ratio)) {
                    $found[] = $node->ratio;
                }
                array_map($walk, get_object_vars($node));
            } elseif (is_array($node)) {
                array_map($walk, $node);
            }
        };
        $walk($page);

        return array_values(array_unique($found));
    }
}
