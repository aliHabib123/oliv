<?php

namespace Tests\Feature\Commerce;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Card 6.6: a store reset removes YottoCode's webhook subscriptions from the client's Shopify store.
 */
class StoreWebhookDeregistrationTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

        $this->tenant = Tenant::create([
            'name' => 'Acme',
            'status' => 'active',
            'shopify_shop_domain' => 'acme.myshopify.com',
            'shopify_admin_token' => 'shpat_static',
        ]);
    }

    private static function deleted(array $errors = []): array
    {
        return ['data' => ['webhookSubscriptionDelete' => ['deletedWebhookSubscriptionId' => $errors === [] ? 'gid://shopify/WebhookSubscription/1' : null, 'userErrors' => $errors]]];
    }

    /** @return list<array{query: string, variables: array}> */
    private function calls(): array
    {
        return Http::recorded()
            ->map(fn (array $pair) => ['query' => $pair[0]['query'], 'variables' => $pair[0]['variables'] ?? []])
            ->values()
            ->all();
    }

    public function test_each_subscription_of_ours_is_deleted(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::sequence()
            ->push(['data' => ['webhookSubscriptions' => ['nodes' => [
                ['id' => 'gid://shopify/WebhookSubscription/1', 'topic' => 'ORDERS_CREATE', 'uri' => 'https://x.test/a'],
                ['id' => 'gid://shopify/WebhookSubscription/2', 'topic' => 'CHECKOUTS_UPDATE', 'uri' => 'https://x.test/b'],
            ]]]])
            ->push(self::deleted())
            ->push(self::deleted([['field' => ['id'], 'message' => 'Webhook subscription does not exist']])),
        ]);

        $topics = app(CommerceManager::class)->forTenant($this->tenant)->deregisterWebhooks();

        $this->assertEqualsCanonicalizing(['orders/create', 'checkouts/update'], $topics);

        $calls = $this->calls();
        $this->assertCount(3, $calls);
        $this->assertStringContainsString('webhookSubscriptions(', $calls[0]['query']);
        $this->assertStringContainsString('webhookSubscriptionDelete(', $calls[1]['query']);
        $this->assertSame('gid://shopify/WebhookSubscription/1', $calls[1]['variables']['id']);
        $this->assertSame('gid://shopify/WebhookSubscription/2', $calls[2]['variables']['id']);
    }

    public function test_nothing_subscribed_deletes_nothing(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::response(['data' => ['webhookSubscriptions' => ['nodes' => []]]])]);

        $this->assertSame([], app(CommerceManager::class)->forTenant($this->tenant)->deregisterWebhooks());
        Http::assertSentCount(1);
    }

    public function test_a_refused_delete_fails(): void
    {
        Http::fake(['acme.myshopify.com/*' => Http::sequence()
            ->push(['data' => ['webhookSubscriptions' => ['nodes' => [
                ['id' => 'gid://shopify/WebhookSubscription/1', 'topic' => 'ORDERS_CREATE', 'uri' => 'https://x.test/a'],
            ]]]])
            ->push(self::deleted([['field' => ['id'], 'message' => 'Access denied']])),
        ]);

        $this->expectException(CommerceException::class);

        app(CommerceManager::class)->forTenant($this->tenant)->deregisterWebhooks();
    }
}
