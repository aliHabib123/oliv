<?php

namespace Tests\Support;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\LandingPages\LandingPagePublisher;
use Tests\Support\Commerce\LandingPageStore;

/**
 * A client (fashion theme, English + Arabic) on LandingPageStore, and its landing pages built
 * from contracts/fixtures/landing-pages-v1 through LandingPagePublisher.
 */
trait LandingPageFixtures
{
    protected LandingPageStore $store;

    protected function landingClient(string $name = 'Acme', array $attributes = []): Tenant
    {
        $this->store ??= LandingPageStore::make();
        app(CommerceManager::class)->extend('fake', fn () => $this->store);

        return Tenant::create($attributes + [
            'name' => $name,
            'status' => 'active',
            'commerce_platform' => 'fake',
            'theme_id' => Theme::where('key', 'fashion')->value('id'),
            'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'ar', 'name' => 'العربية']],
            'default_language' => 'en',
        ]);
    }

    protected static function landingFixture(string $name): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 2)."/contracts/fixtures/landing-pages-v1/{$name}.json"), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The page content a fixture shows; the scope is its chips (every picked category and brand has a chip).
     */
    protected static function contentOf(array $fixture): array
    {
        return [
            'title' => $fixture['title'],
            'banner' => $fixture['banner'],
            'sections' => $fixture['sections'],
            'product_scope' => [
                'categories' => array_column($fixture['products']['filters']['categories'], 'id'),
                'brands' => array_column($fixture['products']['filters']['brands'], 'id'),
            ],
            'starts_at' => $fixture['starts_at'],
            'ends_at' => $fixture['ends_at'],
        ];
    }

    protected function publishedPage(Tenant $tenant, string $handle, array $content): LandingPage
    {
        $publisher = app(LandingPagePublisher::class);
        $page = $publisher->create($tenant, $handle, $content);
        $publisher->publish($page);

        return $page->refresh();
    }

    protected function publishedFixture(Tenant $tenant, string $name): LandingPage
    {
        $fixture = self::landingFixture($name);

        return $this->publishedPage($tenant, $fixture['handle'], self::contentOf($fixture));
    }
}
