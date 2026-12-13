<?php

namespace Tests\Feature\Commerce;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Controllers, middleware and resources reach the store only through CommerceProvider
 * (card 2.4), so a new platform adapter needs no change under app/Http.
 */
class NoDirectStoreCallsTest extends TestCase
{
    /**
     * Files under app/Http allowed to use a Shopify service, with the reason.
     */
    private const ALLOWED = [
        // Onboarding step 1 is the Shopify app install: OAuth consent, HMAC check and token
        // exchange, plus the takeover guard (card S1). There is no platform-neutral form of it;
        // another platform gets its own connect step. ShopifyConnectFlow starts that install for
        // onboarding and the portal's "Reconnect Shopify" (card 6.3).
        'Controllers/Onboarding/ShopifyOnboardingController.php' => [
            'App\Services\Shopify\ShopifyConnectException',
            'App\Services\Shopify\ShopifyConnectFlow',
            'App\Services\Shopify\ShopifyOAuthService',
        ],
    ];

    /**
     * A Shopify service class, the Storefront/Admin GraphQL endpoint or a Shopify auth header.
     */
    private const PATTERN = '~App\\\\Services\\\\Shopify\\\\\w+|/api/[\w-]+/graphql\.json|/admin/api/|X-Shopify-[\w-]+-Token~i';

    public function test_nothing_under_app_http_calls_shopify_directly(): void
    {
        $found = [];

        foreach (File::allFiles(app_path('Http')) as $file) {
            preg_match_all(self::PATTERN, $file->getContents(), $matches);
            $uses = array_values(array_unique($matches[0]));
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if ($uses !== [] && $uses !== (self::ALLOWED[$relative] ?? null)) {
                $found[$relative] = $uses;
            }
        }

        $this->assertSame([], $found, 'Go through CommerceProvider (CommerceManager) instead of calling Shopify from app/Http.');
    }

    /**
     * The Storefront client is the Shopify adapter's transport (card 3.7): catalog, menu and
     * product reads everywhere else (portal pages, widgets, services) go through CommerceProvider.
     */
    public function test_only_the_commerce_layer_uses_the_storefront_client(): void
    {
        $found = [];

        foreach (File::allFiles(app_path()) as $file) {
            $relative = str_replace('\\', '/', $file->getRelativePathname());

            if (str_starts_with($relative, 'Services/Commerce/') || $relative === 'Services/Shopify/ShopifyStorefrontService.php') {
                continue;
            }

            if (str_contains($file->getContents(), 'ShopifyStorefrontService')) {
                $found[] = $relative;
            }
        }

        $this->assertSame([], $found, 'Read the store through CommerceProvider (CommerceManager::forTenant()) instead.');
    }

    public function test_the_allowlist_has_no_stale_entries(): void
    {
        foreach (self::ALLOWED as $relative => $uses) {
            $contents = File::get(app_path('Http/'.$relative));

            foreach ($uses as $use) {
                $this->assertStringContainsString($use, $contents, "{$relative} no longer needs {$use}; drop it from the allowlist.");
            }
        }
    }
}
