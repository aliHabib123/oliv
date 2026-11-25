<?php

namespace Tests\Feature\Commerce;

use App\Http\Middleware\ResolveTenantFromAppKey;
use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Order;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Commerce\FakeCommerceProvider;
use Tests\TestCase;

/**
 * Card S1 QA: the commerce limiters ran before the client was resolved and were keyed on the
 * X-App-Key header, while MySQL matches app_key ignoring case and fullwidth forms, so each
 * spelling of a key got its own bucket. Only the canonical UUID is accepted now, the client
 * is resolved before throttling, and limits count per client. Wrong contacts on one order
 * are capped per hour on the order's own id.
 */
class CommerceRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Tenant $otherTenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1']);

        $this->tenant = Tenant::create(['name' => 'Acme', 'status' => 'active', 'commerce_platform' => 'fake']);
        $this->otherTenant = Tenant::create(['name' => 'Other', 'status' => 'active', 'commerce_platform' => 'fake']);

        $stores = [];
        foreach ([$this->tenant, $this->otherTenant] as $tenant) {
            $stores[$tenant->id] = FakeCommerceProvider::withSampleCatalog();
            $stores[$tenant->id]->orders['fake-order-ksa'] = new Order(id: 'fake-order-ksa', number: '#2001', total: new Money(10000, 'SAR'), email: 'layla@example.com');
        }

        app(CommerceManager::class)->extend('fake', fn (Tenant $tenant) => $stores[$tenant->id]);
    }

    /**
     * The same app key in different letter cases, all resolving to the same client.
     *
     * @return list<string>
     */
    private function spellings(int $count): array
    {
        $key = $this->tenant->app_key;
        $letters = array_keys(array_filter(str_split($key), 'ctype_alpha'));
        $spellings = [];

        for ($i = 0; count($spellings) < $count; $i++) {
            $spelling = $key;
            foreach ($letters as $bit => $position) {
                if ($i >> $bit & 1) {
                    $spelling[$position] = strtoupper($spelling[$position]);
                }
            }
            $spellings[] = $spelling;
        }

        return $spellings;
    }

    private function orderStatus(string $appKey, string $order = '#2001', string $ip = '10.0.0.1')
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/v1/orders/'.rawurlencode($order).'/status?email=nobody%40example.com', ['X-App-Key' => $appKey]);
    }

    public function test_case_variants_resolve_to_the_same_client(): void
    {
        $this->assertCount(5, array_unique($this->spellings(5)));

        foreach ($this->spellings(5) as $spelling) {
            $this->getJson('/api/v1/ping', ['X-App-Key' => $spelling])->assertOk();
        }
    }

    public function test_case_variants_of_the_app_key_share_the_order_status_limit(): void
    {
        config(['commerce.rate_limits.order_status' => 10, 'commerce.rate_limits.orders' => 1000]);

        $spellings = $this->spellings(11);

        foreach (array_slice($spellings, 0, 10) as $spelling) {
            $this->orderStatus($spelling)->assertNotFound();
        }

        $this->orderStatus($spellings[10])->assertStatus(429);
        $this->orderStatus(strtoupper($this->tenant->app_key))->assertStatus(429);
        $this->orderStatus($this->otherTenant->app_key)->assertNotFound();
    }

    public function test_case_variants_of_the_app_key_share_the_catalog_and_orders_limits(): void
    {
        config(['commerce.rate_limits.catalog' => 3, 'commerce.rate_limits.orders' => 3, 'commerce.rate_limits.order_status' => 1000]);

        [$a, $b, $c, $d] = $this->spellings(4);

        foreach ([$a, $b, $c] as $spelling) {
            $this->getJson('/api/v1/catalog/products', ['X-App-Key' => $spelling])->assertOk();
            $this->orderStatus($spelling)->assertNotFound();
        }

        $this->getJson('/api/v1/catalog/products', ['X-App-Key' => $d])->assertStatus(429);
        $this->orderStatus($d)->assertStatus(429);
    }

    public function test_case_variants_of_the_app_key_share_the_scoped_search_limit(): void
    {
        config(['commerce.rate_limits.scoped_search' => 2, 'commerce.rate_limits.catalog' => 1000]);

        [$a, $b, $c] = $this->spellings(3);

        foreach ([$a, $b] as $spelling) {
            $this->getJson('/api/v1/catalog/search?q=linen&collection_id=fake-collection-women', ['X-App-Key' => $spelling])->assertOk();
        }

        $this->getJson('/api/v1/catalog/search?q=linen&collection_id=fake-collection-women', ['X-App-Key' => $c])->assertStatus(429);
    }

    public function test_the_client_is_resolved_before_every_throttle(): void
    {
        $router = app(Router::class);
        $throttled = 0;

        foreach ($router->getRoutes() as $route) {
            $middleware = array_map(fn (string $m): string => explode(':', $m)[0], $router->gatherRouteMiddleware($route));
            $throttle = array_search(ThrottleRequests::class, $middleware, true);

            if ($throttle === false || ! in_array(ResolveTenantFromAppKey::class, $middleware, true)) {
                continue;
            }

            $throttled++;
            $this->assertLessThan($throttle, array_search(ResolveTenantFromAppKey::class, $middleware, true), $route->uri());
            $this->assertSame([], array_values(array_filter(
                array_slice($middleware, 0, $throttle),
                fn (string $m): bool => $m !== ResolveTenantFromAppKey::class && ! str_starts_with($m, 'Illuminate\\'),
            )), $route->uri());
        }

        $this->assertGreaterThanOrEqual(9, $throttled, 'catalog and order routes are throttled');
    }

    public static function nonCanonicalKeys(): array
    {
        $fullwidth = fn (string $key): string => strtr($key, [
            '0' => '０', '1' => '１', '2' => '２', '3' => '３', '4' => '４', '5' => '５', '6' => '６', '7' => '７', '8' => '８', '9' => '９',
            'a' => 'ａ', 'b' => 'ｂ', 'c' => 'ｃ', 'd' => 'ｄ', 'e' => 'ｅ', 'f' => 'ｆ', '-' => '－',
        ]);

        return [
            'one fullwidth digit' => [fn (string $key): string => preg_replace_callback('/\d/', fn ($m) => $fullwidth($m[0]), $key, 1)],
            'one fullwidth letter' => [fn (string $key): string => preg_replace_callback('/[a-f]/', fn ($m) => $fullwidth($m[0]), $key, 1)],
            'fullwidth hyphen' => [fn (string $key): string => preg_replace('/-/', '－', $key, 1)],
            'all fullwidth' => [$fullwidth],
            'no hyphens' => [fn (string $key): string => str_replace('-', '', $key)],
            'braces' => [fn (string $key): string => '{'.$key.'}'],
            'extra character' => [fn (string $key): string => $key.'0'],
        ];
    }

    #[DataProvider('nonCanonicalKeys')]
    public function test_non_canonical_app_keys_are_unknown(Closure $variant): void
    {
        $key = $variant($this->tenant->app_key);
        $this->assertNotSame($this->tenant->app_key, $key);

        // SQLite can't show MySQL's collation matching fullwidth forms to ASCII, so check that
        // such a key is never looked up at all.
        $lookups = 0;
        DB::listen(function (QueryExecuted $query) use (&$lookups): void {
            $lookups += str_contains($query->sql, 'app_key') ? 1 : 0;
        });

        $this->getJson('/api/v1/ping', ['X-App-Key' => $key])
            ->assertNotFound()
            ->assertExactJson(['ok' => false, 'error' => 'Invalid or inactive tenant.']);
        $this->orderStatus($key)->assertNotFound()->assertJson(['error' => 'Invalid or inactive tenant.']);
        $this->assertSame(0, $lookups);
    }

    public function test_uppercase_and_padded_canonical_keys_work_and_share_a_bucket(): void
    {
        config(['commerce.rate_limits.catalog' => 3]);
        $key = $this->tenant->app_key;

        foreach ([$key, strtoupper($key), '  '.$key.' '] as $spelling) {
            $this->getJson('/api/v1/catalog/products', ['X-App-Key' => $spelling])->assertOk();
        }

        $this->getJson('/api/v1/catalog/products', ['X-App-Key' => ucfirst($key)])->assertStatus(429);
    }

    public function test_wrong_contacts_on_one_order_are_capped_per_hour_whatever_its_form_or_ip(): void
    {
        config(['commerce.rate_limits.order_status_failed_contacts' => 3, 'commerce.rate_limits.order_status' => 1000, 'commerce.rate_limits.orders' => 1000]);
        $key = $this->tenant->app_key;
        $right = fn (string $order, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->getJson('/api/v1/orders/'.rawurlencode($order).'/status?email=layla%40example.com', ['X-App-Key' => $key]);

        // Successful lookups don't count.
        foreach (range(1, 5) as $i) {
            $right('#2001', '10.0.1.'.$i)->assertOk();
        }

        $this->orderStatus($key, '#2001', '10.0.0.1')->assertNotFound();
        $this->orderStatus($key, '2001', '10.0.0.2')->assertNotFound();
        $this->orderStatus(strtoupper($key), 'fake-order-ksa', '10.0.0.3')->assertNotFound();

        foreach (['#2001', '2001', 'fake-order-ksa'] as $i => $form) {
            $this->orderStatus($key, $form, '10.0.0.'.(10 + $i))
                ->assertStatus(429)
                ->assertExactJson(['ok' => false, 'error' => 'too_many_attempts'])
                ->assertHeader('Retry-After');
        }

        // Locked for the shopper too until the hour is up; other orders and clients unaffected.
        $right('#2001', '10.0.2.1')->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.2.2'])
            ->getJson('/api/v1/orders/%231001/status?email=sara%40example.com', ['X-App-Key' => $key])
            ->assertOk();
        $this->orderStatus($this->otherTenant->app_key, '#2001', '10.0.2.3')->assertNotFound();
        $this->orderStatus($key, '#9999', '10.0.2.4')->assertNotFound();

        $this->travel(61)->minutes();
        $right('#2001', '10.0.2.5')->assertOk();
    }
}
