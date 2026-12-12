<?php

namespace Tests\Feature;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Collection;
use App\Services\Commerce\Exceptions\UnauthorizedException;
use App\Services\Shopify\ShopifyAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Card 6.16 QA: the category menu is found by handle across every page, and bad connections are told apart. */
class ShopifyMenuUpsertTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'Acme', 'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_storefront_token' => 'sf', 'shopify_admin_token' => 'admin',
        ]);
    }

    private function menus(array $handles, bool $more, ?string $cursor = null): array
    {
        return ['data' => ['menus' => [
            'edges' => array_map(fn (string $h): array => ['node' => ['id' => 'gid://shopify/Menu/'.$h, 'handle' => $h]], $handles),
            'pageInfo' => ['hasNextPage' => $more, 'endCursor' => $cursor],
        ]]];
    }

    public function test_the_existing_menu_is_found_on_a_later_page_and_updated_not_duplicated(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->data();

            return match (true) {
                str_contains($body['query'], 'GetMenus') && ($body['variables']['after'] ?? null) === null => Http::response($this->menus(['main-menu', 'footer'], true, 'c1')),
                str_contains($body['query'], 'GetMenus') => Http::response($this->menus(['flutter-menu'], false)),
                str_contains($body['query'], 'menuUpdate') => Http::response(['data' => ['menuUpdate' => ['menu' => ['id' => 'gid://shopify/Menu/flutter-menu'], 'userErrors' => []]]]),
                default => Http::response(['data' => ['menuCreate' => ['menu' => ['id' => 'x'], 'userErrors' => []]]]),
            };
        });

        $result = app(ShopifyAdminService::class)->upsertFlutterMenu($this->tenant, [['id' => 'gid://shopify/Collection/1', 'title' => 'Shoes']]);

        $this->assertSame('gid://shopify/Menu/flutter-menu', $result['menu_id']);
        Http::assertNotSent(fn (Request $r) => str_contains($r['query'], 'menuCreate'));
        Http::assertSent(fn (Request $r) => str_contains($r['query'], 'menuUpdate')
            && $r['variables']['id'] === 'gid://shopify/Menu/flutter-menu'
            && $r['variables']['items'] === [['title' => 'Shoes', 'type' => 'COLLECTION', 'resourceId' => 'gid://shopify/Collection/1']]);
    }

    public function test_a_menu_is_created_only_when_no_page_has_it(): void
    {
        Http::fake(function (Request $request) {
            $body = $request->data();

            return match (true) {
                str_contains($body['query'], 'GetMenus') && ($body['variables']['after'] ?? null) === null => Http::response($this->menus(['a'], true, 'c1')),
                str_contains($body['query'], 'GetMenus') => Http::response($this->menus(['b'], false)),
                default => Http::response(['data' => ['menuCreate' => ['menu' => ['id' => 'gid://shopify/Menu/new'], 'userErrors' => []]]]),
            };
        });

        $this->assertSame('gid://shopify/Menu/new', app(ShopifyAdminService::class)->upsertFlutterMenu($this->tenant, [['id' => 'g', 'title' => 'T']])['menu_id']);
        Http::assertSent(fn (Request $r) => str_contains($r['query'], 'menuCreate'));
    }

    public function test_a_repeating_cursor_cannot_loop_forever(): void
    {
        Http::fake(function (Request $request) {
            return str_contains($request->data()['query'], 'GetMenus')
                ? Http::response($this->menus(['main-menu'], true, 'same'))
                : Http::response(['data' => ['menuCreate' => ['menu' => ['id' => 'gid://shopify/Menu/new'], 'userErrors' => []]]]);
        });

        $this->assertNull(app(ShopifyAdminService::class)->getMenuIdByHandle($this->tenant, 'flutter-menu'));
        Http::assertSentCount(2);
    }

    public function test_a_refused_connection_is_unauthorized_for_the_provider(): void
    {
        Http::fake(['*' => Http::response('nope', 401)]);

        $this->expectException(UnauthorizedException::class);

        app(CommerceManager::class)->forTenant($this->tenant)->replaceCategories([new Collection('gid://shopify/Collection/1', 'Shoes')]);
    }

    public function test_access_denied_graphql_errors_are_unauthorized_too(): void
    {
        Http::fake(['*' => Http::response(['errors' => [['message' => 'x', 'extensions' => ['code' => 'ACCESS_DENIED']]]])]);

        $this->expectException(UnauthorizedException::class);

        app(CommerceManager::class)->forTenant($this->tenant)->replaceCategories([new Collection('gid://shopify/Collection/1', 'Shoes')]);
    }
}
