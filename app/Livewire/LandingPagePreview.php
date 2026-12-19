<?php

namespace App\Livewire;

use App\Livewire\Concerns\PreviewsCountry;
use App\Models\AppConfiguration;
use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\Branding\BrandingPreview;
use App\Services\ClientLanguages;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Countries\CountryTargeting;
use App\Services\EditingLanguage;
use App\Services\Home\CatalogLookup;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeStoreHealth;
use App\Services\LandingPages\LandingPageService;
use App\Services\LandingPages\LandingPageValidator;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Phone preview of a landing page as the editor holds it (card 3.21), drawn like the app's landing page
 * (card 8.9, yottocode-app landing_page_screen.dart): the app bar with the back arrow and the title, the banner,
 * the sections (drawn like the Home screen preview, HomePreview), the category and brand chips (none picked,
 * as the page opens) and the first products in two columns. A switch between the client's languages, like
 * the Home screen preview.
 *
 * Products are the client's own, read once per scope and language through the cached commerce reads
 * (CommerceManager, as /v1/catalog) and at most PRODUCTS of them: the page's categories and brands, or the
 * store's newest until the client picks some. When the store can't be read: the industry's sample products,
 * marked as samples. A scope with no products shows the app's "No products here yet".
 *
 * On the editor it follows the form through the `landing-preview-updated` event. The client is
 * always the signed-in user's own.
 */
class LandingPagePreview extends Component
{
    use PreviewsCountry;

    public const EVENT = 'landing-preview-updated';

    /** Product cards drawn under the chips (the first two rows of the app's grid). */
    public const PRODUCTS = 4;

    /** Where the drawn products come from: the page's scope, the store's newest, samples, or none in the scope. */
    public const FROM_SCOPE = 'scope';

    public const FROM_NEWEST = 'newest';

    public const FROM_SAMPLES = 'samples';

    public const FROM_NONE = 'none';

    /** @var array{title?: mixed, banner?: mixed, sections?: mixed, product_scope?: mixed} */
    #[Locked]
    public array $content = [];

    public string $locale = 'en';

    #[Locked]
    public bool $followsEditor = true;

    /**
     * Products last read for the scope and language ($productsKey), so typing elsewhere doesn't read the store again.
     *
     * @var list<array<string, mixed>>|null
     */
    #[Locked]
    public ?array $readProducts = null;

    #[Locked]
    public string $productsKey = '';

    public function mount(array $content = [], bool $followsEditor = true): void
    {
        $this->content = $content;
        $this->followsEditor = $followsEditor;
        // Card 9.4: in an editor the phone shows the language being edited (the "Editing:" switch).
        $this->locale = ($tenant = $this->tenant()) ? ($this->followsEditor ? EditingLanguage::current($tenant) : $tenant->defaultLanguage()) : $this->locale;
    }

    #[On(self::EVENT)]
    public function updateContent(array $content = []): void
    {
        if ($this->followsEditor) {
            $this->content = $content;
        }
    }

    /** Card 9.4: the editor's "Editing:" switch changed language. */
    #[On(EditingLanguage::EVENT)]
    public function followEditingLanguage(string $language = ''): void
    {
        if ($this->followsEditor) {
            $this->setLocale($language);
        }
    }

    public function setLocale(string $locale): void
    {
        $tenant = $this->tenant();
        $this->locale = $tenant ? HomePreview::locale($tenant, $locale) : $this->locale;
    }

    protected function previewClient(): ?Tenant
    {
        return $this->tenant();
    }

    /** The signed-in user's own client. */
    private function tenant(): ?Tenant
    {
        $tenantId = auth()->user()?->tenant_id;

        return $tenantId ? Tenant::with('theme')->find($tenantId) : null;
    }

    public function render(): View
    {
        $tenant = $this->tenant();

        return view('livewire.landing-page-preview', [
            'preview' => $tenant ? $this->build($tenant) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
            'countries' => $this->followsEditor ? $this->previewCountries($tenant) : [],
            // Card 9.3: the picked country's name when the page isn't for it (shoppers there get "no longer available").
            'notShownIn' => $tenant && ($country = $this->previewCountry($tenant)) !== null && ! CountryTargeting::allows($tenant, $this->content[CountryTargeting::KEY] ?? null, $country)
                ? collect($this->previewCountries($tenant))->firstWhere('code', $country)['label'] ?? $country
                : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(Tenant $tenant): array
    {
        $sections = array_slice(HomeScreenPreview::limit(is_array($this->content['sections'] ?? null) ? $this->content['sections'] : []), 0, LandingPageValidator::MAX_WIDGETS);
        $sections = $this->forPreviewCountry($tenant, $sections);
        $preview = app(HomePreview::class)->build($tenant, $sections, $this->locale);
        $locale = $preview['locale'];
        $t = fn (mixed $text): ?string => HomePreview::text($text, $locale, $tenant->defaultLanguage());

        $banner = is_array($this->content['banner'] ?? null) ? $this->content['banner'] : [];
        $banner = [
            // Card 9.4: the banner's picture for the language shown, else its picture.
            'image' => HomePreview::picture($banner, $locale),
            'title' => $t($banner['title'] ?? null),
            'text' => $t($banner['text'] ?? null),
            'cta' => $t(is_array($banner['cta'] ?? null) ? ($banner['cta']['label'] ?? null) : null),
        ];

        $scope = LandingPage::productScope($this->content['product_scope'] ?? null);
        [$products, $from] = $this->products($tenant, $scope, $locale);
        $word = fn (string $key): string => ClientLanguages::translation("storefront.screens.{$key}", $locale) ?? (string) __("storefront.screens.{$key}", [], 'en');

        return [
            ...$preview,
            'title' => $t($this->content['title'] ?? null),
            'banner' => array_filter($banner) === [] ? null : $banner,
            'chips' => $this->chips($tenant, $scope),
            'has_scope' => $scope['categories'] !== [] || $scope['brands'] !== [],
            // Card 8.16: the Fashion card shows the brand first when the client shows brands (product_card.dart).
            'show_brands' => self::showsBrands($tenant),
            'products' => array_map(fn (array $product): array => [
                ...$product,
                'name' => self::nameWithoutBrand($product),
            ], $products),
            'from' => $from,
            'placeholder' => $from === self::FROM_SAMPLES,
            'empty' => ['title' => $word('landing_no_products_title'), 'text' => $word('landing_no_products_subtitle')],
        ];
    }

    /** Whether the app shows brands on product cards: the client's "Show brands" setting (off when never saved, as in the app). */
    private static function showsBrands(Tenant $tenant): bool
    {
        $config = AppConfiguration::where('tenant_id', $tenant->id)->value('config');

        return is_array($config) && ($config['basic']['show_brands'] ?? false) === true;
    }

    /**
     * The card's second line under the brand: the product's name with the brand's first mention taken out
     * (the app's productSubtitleWithoutBrand).
     *
     * @param  array<string, mixed>  $product
     */
    private static function nameWithoutBrand(array $product): string
    {
        $title = (string) ($product['title'] ?? '');
        $brand = (string) ($product['brand'] ?? '');

        return trim($brand === '' ? $title : Str::replaceFirst($brand, '', $title));
    }

    /**
     * Chip rows as the app has them: categories (their last menu name), then brands (as the store names them).
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return array{categories: list<string>, brands: list<string>}
     */
    private function chips(Tenant $tenant, array $scope): array
    {
        $chips = ['categories' => [], 'brands' => []];

        if ($scope['categories'] === [] && $scope['brands'] === []) {
            return $chips;
        }

        $lookup = CatalogLookup::for($tenant);

        foreach (array_slice($scope['categories'], 0, 8) as $id) {
            $label = $lookup->label('category', $id);

            if ($label !== null) {
                $parts = explode(' › ', $label);
                $chips['categories'][] = end($parts);
            }
        }

        $brands = $scope['brands'] === [] ? [] : $lookup->search('brand', null);

        foreach (array_slice($scope['brands'], 0, 8) as $id) {
            $chips['brands'][] = $brands[$id] ?? $lookup->label('brand', $id) ?? $id;
        }

        return $chips;
    }

    /**
     * The products drawn and where they come from: the page's scope (or the store's newest before one is
     * picked), read once per scope and language; samples when the store can't be read.
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return array{0: list<array<string, mixed>>, 1: string}
     */
    private function products(Tenant $tenant, array $scope, string $locale): array
    {
        $hasScope = $scope['categories'] !== [] || $scope['brands'] !== [];

        if (! BrandingPreview::canReadStore($tenant)) {
            return [array_slice(BrandingPreview::samplesFor($tenant), 0, self::PRODUCTS), self::FROM_SAMPLES];
        }

        $key = md5((string) json_encode([$scope, $locale]));

        if ($this->productsKey !== $key) {
            $this->productsKey = $key;
            $this->readProducts = $hasScope
                ? $this->scopeProducts($tenant, $scope, $locale)
                : CatalogLookup::for($tenant)->railProducts(['type' => 'newest'], self::PRODUCTS, $locale);
        }

        return match (true) {
            $this->readProducts === null => [array_slice(BrandingPreview::samplesFor($tenant), 0, self::PRODUCTS), self::FROM_SAMPLES],
            $this->readProducts !== [] => [array_slice($this->readProducts, 0, self::PRODUCTS), $hasScope ? self::FROM_SCOPE : self::FROM_NEWEST],
            $hasScope => [[], self::FROM_NONE],
            // A store with no products at all: samples, so the page still shows how the grid looks.
            default => [array_slice(BrandingPreview::samplesFor($tenant), 0, self::PRODUCTS), self::FROM_SAMPLES],
        };
    }

    /**
     * The scope's first products, as the app's grid starts; null when the store can't be read.
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return list<array<string, mixed>>|null
     */
    private function scopeProducts(Tenant $tenant, array $scope, string $locale): ?array
    {
        if (HomeStoreHealth::isDown($tenant->id)) {
            return null;
        }

        $context = in_array($locale, CommerceContext::languages(), true) ? new CommerceContext($locale) : null;

        try {
            $page = HomeStoreHealth::read(fn () => app(LandingPageService::class)->products(
                $tenant, ['product_scope' => $scope], null, null, ProductSort::Default, self::PRODUCTS, null, $context,
            ));
        } catch (\Throwable $exception) {
            HomeStoreHealth::failed($tenant->id, $exception, ['while' => 'previewing a landing page']);

            return null;
        }

        return array_values(array_map(fn (Product $product): array => CatalogLookup::productCard($product), array_slice($page->items, 0, self::PRODUCTS)));
    }
}
