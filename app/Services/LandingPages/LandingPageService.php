<?php

namespace App\Services\LandingPages;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Models\Theme;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Category;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\Exceptions\NotFoundException;
use App\Services\Commerce\IdCodec;
use App\Services\Countries\CountryTargeting;
use App\Services\Home\GridSourceResolver;
use App\Services\Home\ResolverStores;
use App\Services\Home\ServedSections;
use App\Support\LocalizedText;
use App\Support\StoredImage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Serves landing pages (contracts/landing-pages/v1): GET /v1/landing-pages/{handle} (build()) and
 * its products (products()).
 *
 * A client's published page is cached per client (LandingPageCache, bumped on publish): images
 * with their full address, widgets of the types the client's theme allows. Per request: the
 * dates (UTC; outside them the page is not served), the shopper's country (card 9.3: a page or
 * section for other countries is not served), section schedules, grids filled from the
 * store and the filter chips, whose titles are read from the store in each of the client's
 * languages like home grids (cached per client by CachingCommerceProvider).
 */
class LandingPageService
{
    public function __construct(
        private ServedSections $served,
        private GridSourceResolver $grids,
        private CommerceManager $commerce,
        private IdCodec $ids,
    ) {}

    /**
     * The page as the API serves it, or null when the client has no published page with this
     * handle or it is outside its dates.
     *
     * @return array<string, mixed>|null
     */
    public function build(Tenant $tenant, string $handle, ?CommerceContext $context = null): ?array
    {
        $now = Carbon::now();
        $page = $this->live($tenant, $handle, $now, $context?->country);

        if ($page === null) {
            return null;
        }

        // Card 9.4 QA: never a picture "for" the default language (it is the image).
        $page = StoredImage::withoutPicturesIn($page, $tenant->defaultLanguage());

        $sections = $this->served->visible(
            CountryTargeting::filter($tenant, $page['sections'], $context?->country),
            $page['theme'],
            $now,
            ['tenant_id' => $tenant->id, 'landing_page_id' => $page['id']],
            $page['id'],
            fn (string $notice): bool => LandingPageCache::firstNotice($tenant->id, $notice),
            'Landing page',
        );

        return [
            'ok' => true,
            'version' => 1,
            'handle' => $page['handle'],
            'title' => $page['title'],
            'banner' => $page['banner'],
            'sections' => array_slice($this->grids->resolve($sections, $tenant, $context), 0, LandingPageValidator::MAX_WIDGETS),
            'products' => ['filters' => $this->filters($tenant, $page['product_scope'], $context)],
            'starts_at' => $page['starts_at'],
            'ends_at' => $page['ends_at'],
        ];
    }

    /**
     * The stored part of a published page inside its dates and for the shopper's country, or null.
     *
     * @return array{id: int, handle: string, title: array, banner: ?array, sections: list<array>, theme: array, product_scope: array{categories: list<string>, brands: list<string>}, starts_at: ?string, ends_at: ?string, countries: list<string>}|null
     */
    public function live(Tenant $tenant, string $handle, ?Carbon $now = null, ?string $country = null): ?array
    {
        $page = $this->stored($tenant, $handle);
        $now ??= Carbon::now();

        if ($page === null
            || ($page['starts_at'] !== null && Carbon::parse($page['starts_at'])->gt($now))
            || ($page['ends_at'] !== null && Carbon::parse($page['ends_at'])->lte($now))
            || ! CountryTargeting::allows($tenant, $page['countries'] ?? [], $country)) {
            return null;
        }

        return $page;
    }

    /**
     * One page of the landing page's products, always within its scope: in any of its categories
     * and/or by any of its brands. $category and $brand (chip ids, already checked against the
     * scope) narrow it further. A category the store no longer has gives an empty page.
     *
     * @param  array{product_scope: array{categories: list<string>, brands: list<string>}}  $page  from live()
     *
     * @throws CommerceException when the store can't be read
     */
    public function products(Tenant $tenant, array $page, ?string $category, ?string $brand, ProductSort $sort, int $first, ?string $after, ?CommerceContext $context = null): ProductPage
    {
        $platform = $tenant->commercePlatform();
        $decode = fn (array $ids): array => array_map(fn (string $id) => $this->ids->decode($platform, $id), $ids);
        $scope = $page['product_scope'];

        $query = new ProductQuery(
            collectionId: $category === null ? null : $this->ids->decode($platform, $category),
            brands: $brand === null ? $decode($scope['brands']) : [$this->ids->decode($platform, $brand)],
            sort: $sort,
            first: $first,
            after: $after,
            collectionIds: $category === null ? $decode($scope['categories']) : [],
        );

        try {
            return $this->commerce->forTenant($tenant, $context)->products($query);
        } catch (NotFoundException) {
            return new ProductPage([]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function stored(Tenant $tenant, string $handle): ?array
    {
        if (strlen($handle) > LandingPage::HANDLE_MAX || ! preg_match(LandingPage::HANDLE_PATTERN, $handle)) {
            return null;
        }

        // Only found pages are cached, so unknown handles can't fill the cache.
        $key = LandingPageCache::key($tenant->id, $handle);
        $page = Cache::get($key);

        if ($page === null && ($page = $this->load($tenant, $handle)) !== null) {
            Cache::put($key, $page, LandingPageCache::TTL);
        }

        return $page;
    }

    private function load(Tenant $tenant, string $handle): ?array
    {
        $page = LandingPage::forTenant($tenant)->published()->where('handle', $handle)->first();
        $theme = $tenant->theme ?? Theme::default();

        if (! $page || ! $theme) {
            return null;
        }

        $content = $page->publishedContent();
        $context = ['tenant_id' => $tenant->id, 'landing_page_id' => $page->id];
        $firstNotice = fn (string $notice): bool => LandingPageCache::firstNotice($tenant->id, $notice);

        $sections = array_values(array_filter(
            $content['sections'],
            fn ($section) => is_array($section) && ! in_array($section['type'] ?? null, LandingPageValidator::EXCLUDED_TYPES, true),
        ));

        return [
            'id' => $page->id,
            'handle' => $page->handle,
            'title' => $content['title'] ?? [],
            'banner' => $this->banner($content['banner'], $context, $firstNotice),
            'sections' => $this->served->withImages($sections, $theme, $context, $page->id, $firstNotice, 'Landing page'),
            'theme' => $theme->toContract(),
            'product_scope' => $content['product_scope'],
            'starts_at' => $content['starts_at'],
            'ends_at' => $content['ends_at'],
            'countries' => $content['countries'],
        ];
    }

    /**
     * The banner with its image's full address; without its image file it is not served.
     */
    private function banner(?array $banner, array $context, \Closure $firstNotice): ?array
    {
        if ($banner === null) {
            return null;
        }

        $served = StoredImage::serve(['banner' => $banner], $missing)['banner'];

        if (! isset($served['image'])) {
            if ($firstNotice("missing_image:{$context['landing_page_id']}:banner")) {
                Log::warning('Landing page banner not shown: its image is missing from storage', $context);
            }

            return null;
        }

        return $served;
    }

    /**
     * The chips: one per category in the scope whose title the store gives (menu title, else the
     * collection's), and one per brand (the store's name, else its id).
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return array{categories: list<array{id: string, title: array<string, string>}>, brands: list<array{id: string, name: string}>}
     */
    private function filters(Tenant $tenant, array $scope, ?CommerceContext $context): array
    {
        $stores = new ResolverStores($this->commerce, $tenant, $context);
        $platform = $tenant->commercePlatform();

        return [
            'categories' => $scope['categories'] === [] ? [] : $this->categoryChips($stores, $scope['categories'], $platform),
            'brands' => $scope['brands'] === [] ? [] : $this->brandChips($stores, $scope['brands'], $platform),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, title: array<string, string>}>
     */
    private function categoryChips(ResolverStores $stores, array $ids, string $platform): array
    {
        try {
            $menu = $stores->categories();
        } catch (\Throwable) {
            $menu = [];
        }

        $translated = [];
        $chips = [];

        foreach ($ids as $id) {
            $collectionId = $this->ids->decode($platform, $id);
            $node = $this->find($menu, $collectionId);
            $titles = [$stores->defaultLanguage => $node?->title ?? $stores->collectionTitle($collectionId)];

            foreach ($stores->otherLanguages as $language) {
                if ($node !== null) {
                    $translated[$language] ??= $this->titles($stores->translatedCategories($language) ?? []);
                    $titles[$language] = $translated[$language][$node->id] ?? null;
                } else {
                    $titles[$language] = $titles[$stores->defaultLanguage] === null ? null : $stores->collectionTitle($collectionId, $language);
                }
            }

            $title = LocalizedText::clean($titles);

            if ($title === null || ! isset($title[$stores->defaultLanguage])) {
                continue;
            }

            // A translation equal to the default language's title is no translation.
            $default = $title[$stores->defaultLanguage];
            $chips[] = ['id' => $id, 'title' => array_filter($title, fn (string $text, string $language) => $language === $stores->defaultLanguage || $text !== $default, ARRAY_FILTER_USE_BOTH)];
        }

        return $chips;
    }

    /**
     * @param  list<string>  $ids
     * @return list<array{id: string, name: string}>
     */
    private function brandChips(ResolverStores $stores, array $ids, string $platform): array
    {
        try {
            $names = [];

            foreach ($stores->brands(PHP_INT_MAX) as $brand) {
                $names[$brand->id] = $brand->name;
            }
        } catch (\Throwable) {
            $names = [];
        }

        return array_map(function (string $id) use ($names, $platform): array {
            $name = trim((string) ($names[$this->ids->decode($platform, $id)] ?? ''));

            return ['id' => $id, 'name' => $name !== '' ? $name : $id];
        }, $ids);
    }

    /**
     * @param  list<Category>  $categories
     */
    private function find(array $categories, string $collectionId): ?Category
    {
        foreach ($categories as $category) {
            if ($category->collectionId === $collectionId) {
                return $category;
            }

            if ($found = $this->find($category->children, $collectionId)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  list<Category>  $categories
     * @return array<string, string> category id => title
     */
    private function titles(array $categories): array
    {
        $titles = [];

        foreach ($categories as $category) {
            $titles[$category->id] = $category->title;
            $titles += $this->titles($category->children);
        }

        return $titles;
    }
}
