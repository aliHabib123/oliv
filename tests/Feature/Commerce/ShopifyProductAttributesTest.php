<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CachingCommerceProvider;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Shopify\ShopifyMapper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\ShopifyFixtures;
use Tests\TestCase;

class ShopifyProductAttributesTest extends TestCase
{
    use RefreshDatabase;

    private const GROCERY_ID = 'gid://shopify/Product/1005';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'storefront-token',
            'shopify_admin_token' => 'admin-token',
        ]);
    }

    private function provider(): CachingCommerceProvider
    {
        return app(CommerceManager::class)->forTenant($this->tenant);
    }

    public function test_origin_and_pack_size_map_to_neutral_attributes(): void
    {
        ShopifyFixtures::fake(['Product' => 'product_grocery']);

        $product = $this->provider()->product(self::GROCERY_ID);

        $this->assertSame(['origin' => 'Oman', 'pack_size' => '1 kg'], $product->attributes);
        $this->assertSame('1 kg', $product->toArray()['variants'][0]['pack_size']);
    }

    public function test_a_variant_pack_size_overrides_the_products(): void
    {
        ShopifyFixtures::fake(['Product' => 'product_grocery']);

        $variants = $this->provider()->product(self::GROCERY_ID)->variants;

        $this->assertSame(['1 kg', '500 g', '12 pieces'], array_map(fn ($variant) => $variant->packSize, $variants));
    }

    public function test_products_without_the_metafields_have_neither(): void
    {
        ShopifyFixtures::fake();

        [$product] = $this->provider()->productsByIds([ShopifyFixtures::OTHER_PRODUCT_ID]);

        $this->assertArrayNotHasKey('origin', $product->attributes);
        $this->assertArrayNotHasKey('pack_size', $product->attributes);
        $this->assertNull($product->variants[0]->packSize);
    }

    public function test_the_product_query_asks_for_the_configured_metafields(): void
    {
        ShopifyFixtures::fake();

        $this->provider()->product(ShopifyFixtures::PRODUCT_ID);
        $this->provider()->products();

        foreach ([ShopifyFixtures::documentsFor('Product')[0], ShopifyFixtures::documentsFor('Products')[0]] as $document) {
            $this->assertStringContainsString('{namespace: "custom", key: "origin"}', $document);
            $this->assertStringContainsString('{namespace: "custom", key: "pack_size"}', $document);
            $this->assertStringContainsString('metafields(identifiers: [{namespace: "custom", key: "pack_size"}]) { namespace key type value }', $document);
        }
    }

    public function test_metafield_keys_come_from_config(): void
    {
        config([
            'commerce.shopify.metafields.origin' => ['namespace' => 'specs', 'key' => 'country_of_origin'],
            'commerce.shopify.variant_metafields' => [],
        ]);
        ShopifyFixtures::fake();

        $this->provider()->product(ShopifyFixtures::PRODUCT_ID);
        $document = ShopifyFixtures::documentsFor('Product')[0];

        $this->assertStringContainsString('{namespace: "specs", key: "country_of_origin"}', $document);
        $this->assertStringNotContainsString('key: "origin"', $document);
        $this->assertSame(1, substr_count($document, 'metafields(identifiers:'));
    }

    public function test_other_metafield_keys_map_to_the_same_neutral_names(): void
    {
        $mapper = new ShopifyMapper(null, ['origin' => ['namespace' => 'specs', 'key' => 'country_of_origin']]);

        $product = $mapper->product(['id' => 'p', 'metafields' => [
            ['namespace' => 'specs', 'key' => 'country_of_origin', 'type' => 'single_line_text_field', 'value' => 'Oman'],
        ]]);

        $this->assertSame(['origin' => 'Oman'], $product->attributes);
    }

    public static function displayValues(): array
    {
        return [
            'text' => ['single_line_text_field', ' Oman ', 'Oman'],
            'kilograms' => ['weight', '{"value":1.0,"unit":"KILOGRAMS"}', '1 kg'],
            'grams' => ['weight', '{"value":500,"unit":"GRAMS"}', '500 g'],
            'fractional kilograms' => ['weight', '{"value":2.5,"unit":"kg"}', '2.5 kg'],
            'pounds' => ['weight', '{"value":2,"unit":"POUNDS"}', '2 lb'],
            'liters' => ['volume', '{"value":1,"unit":"LITERS"}', '1 L'],
            'milliliters' => ['volume', '{"value":250.0,"unit":"MILLILITERS"}', '250 ml'],
            'short milliliters' => ['volume', '{"value":330,"unit":"ml"}', '330 ml'],
            'fluid ounces' => ['volume', '{"value":12,"unit":"FLUID_OUNCES"}', '12 fl oz'],
            'unknown unit' => ['weight', '{"value":1,"unit":"STONES"}', null],
            'not a number' => ['volume', '{"value":"a lot","unit":"LITERS"}', null],
            'broken json' => ['weight', '1 kg', null],
            'empty text' => ['single_line_text_field', '  ', null],
            'integer' => ['number_integer', '6', '6'],
            'decimal' => ['number_decimal', '1.5', '1.5'],
            'not numeric' => ['number_integer', 'six', null],
            'unknown type' => ['boolean', 'true', null],
            'list type' => ['list.single_line_text_field', '["Oman"]', null],
            'number list' => ['list.number_integer', '[6]', null],
            'metaobject' => ['metaobject_reference', 'gid://shopify/Metaobject/1', null],
        ];
    }

    #[DataProvider('displayValues')]
    public function test_pack_size_display_value(string $type, string $value, ?string $expected): void
    {
        $mapper = new ShopifyMapper(null, ['pack_size' => ['namespace' => 'custom', 'key' => 'pack_size']]);

        $product = $mapper->product(['id' => 'p', 'metafields' => [
            ['namespace' => 'custom', 'key' => 'pack_size', 'type' => $type, 'value' => $value],
        ]]);

        $this->assertSame($expected, $product->attributes['pack_size'] ?? null);
    }

    public function test_empty_maps_encode_as_json_objects(): void
    {
        $product = (new ShopifyMapper)->product(['id' => 'p', 'variants' => ['nodes' => [['id' => 'v']]]]);

        $this->assertSame('{}', json_encode($product->toArray()['attributes']));
        $this->assertSame('{}', json_encode($product->toArray()['variants'][0]['options']));
    }

    public function test_catalog_responses_send_empty_attributes_as_an_object(): void
    {
        ShopifyFixtures::fake();
        $headers = ['X-App-Key' => $this->tenant->app_key];

        foreach (['products', 'products/by-ids?ids[]='.urlencode(ShopifyFixtures::OTHER_PRODUCT_ID)] as $uri) {
            $content = $this->getJson("/api/v1/catalog/{$uri}", $headers)->assertOk()->getContent();

            $this->assertStringContainsString('"attributes":{}', $content, $uri);
            $this->assertStringNotContainsString('"attributes":[]', $content, $uri);
        }
    }

    public function test_cache_keys_are_unaffected(): void
    {
        ShopifyFixtures::fake(['Product' => 'product_grocery']);
        $provider = $this->provider();

        $key = sprintf('commerce:%d:v1:product:%s', $this->tenant->id, sha1(json_encode(['shopify', (new CommerceContext)->toArray(), [self::GROCERY_ID]])));
        $this->assertSame($key, $provider->key('product', [self::GROCERY_ID]));

        $first = $provider->product(self::GROCERY_ID);
        $cached = $this->provider()->product(self::GROCERY_ID);

        Http::assertSentCount(1);
        $this->assertEquals($first, $cached);
        $this->assertSame('500 g', $cached->variants[1]->packSize);

        config(['commerce.shopify.metafields.origin' => ['namespace' => 'specs', 'key' => 'country_of_origin']]);
        $this->assertSame($key, $this->provider()->key('product', [self::GROCERY_ID]));
    }
}
