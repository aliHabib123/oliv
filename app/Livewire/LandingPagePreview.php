<?php

namespace App\Livewire;

use App\Models\LandingPage;
use App\Models\Tenant;
use App\Services\Commerce\Data\CommerceContext;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Product;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Home\CatalogLookup;
use App\Services\Home\HomePreview;
use App\Services\Home\HomeStoreHealth;
use App\Services\LandingPages\LandingPageService;
use App\Services\LandingPages\LandingPageValidator;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Phone preview of a landing page as the editor holds it (card 3.21): the app bar title, the
 * banner, the sections (drawn like the Home screen preview, HomePreview), then the filter chips
 * and a few products from the page's categories and brands (sample cards when the store can't
 * be read). A switch between the client's languages, like the Home screen preview.
 *
 * On the editor it follows the form through the `landing-preview-updated` event. The client is
 * always the signed-in user's own.
 */
class LandingPagePreview extends Component
{
    public const EVENT = 'landing-preview-updated';

    /** Product cards drawn under the chips. */
    public const SAMPLE_PRODUCTS = 4;

    /** @var array{title?: mixed, banner?: mixed, sections?: mixed, product_scope?: mixed} */
    #[Locked]
    public array $content = [];

    public string $locale = 'en';

    #[Locked]
    public bool $followsEditor = true;

    /**
     * Products last read for the scope ($sampleKey), so typing elsewhere doesn't read the store again.
     *
     * @var list<array<string, mixed>>|null
     */
    #[Locked]
    public ?array $sampleProducts = null;

    #[Locked]
    public string $sampleKey = '';

    public function mount(array $content = [], bool $followsEditor = true): void
    {
        $this->content = $content;
        $this->followsEditor = $followsEditor;
        $this->locale = ($tenant = $this->tenant()) ? $tenant->defaultLanguage() : $this->locale;
    }

    #[On(self::EVENT)]
    public function updateContent(array $content = []): void
    {
        if ($this->followsEditor) {
            $this->content = $content;
        }
    }

    public function setLocale(string $locale): void
    {
        $tenant = $this->tenant();
        $this->locale = $tenant ? HomePreview::locale($tenant, $locale) : $this->locale;
    }

    /** The signed-in user's own client. */
    private function tenant(): ?Tenant
    {
        $tenantId = auth()->user()?->tenant_id;

        return $tenantId ? Tenant::find($tenantId) : null;
    }

    public function render(): View
    {
        $tenant = $this->tenant();

        return view('livewire.landing-page-preview', [
            'preview' => $tenant ? $this->build($tenant) : null,
            'languages' => $tenant?->contentLanguages() ?? [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function build(Tenant $tenant): array
    {
        $sections = array_slice(HomeScreenPreview::limit(is_array($this->content['sections'] ?? null) ? $this->content['sections'] : []), 0, LandingPageValidator::MAX_WIDGETS);
        $preview = app(HomePreview::class)->build($tenant, $sections, $this->locale);
        $locale = $preview['locale'];
        $t = fn (mixed $text): ?string => HomePreview::text($text, $locale, $tenant->defaultLanguage());

        $banner = is_array($this->content['banner'] ?? null) ? $this->content['banner'] : [];
        $banner = [
            'image' => HomePreview::image($banner['image'] ?? null),
            'title' => $t($banner['title'] ?? null),
            'text' => $t($banner['text'] ?? null),
            'cta' => $t(is_array($banner['cta'] ?? null) ? ($banner['cta']['label'] ?? null) : null),
        ];

        $scope = LandingPage::productScope($this->content['product_scope'] ?? null);
        [$products, $placeholder] = $this->products($tenant, $scope, $locale);

        return [
            ...$preview,
            'title' => $t($this->content['title'] ?? null),
            'banner' => array_filter($banner) === [] ? null : $banner,
            'chips' => $this->chips($tenant, $scope),
            'has_scope' => $scope['categories'] !== [] || $scope['brands'] !== [],
            'products' => $products,
            'placeholder' => $placeholder,
        ];
    }

    /**
     * Chip names: categories as their last menu name, brands as the store names them.
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return list<string>
     */
    private function chips(Tenant $tenant, array $scope): array
    {
        if ($scope['categories'] === [] && $scope['brands'] === []) {
            return [];
        }

        $lookup = CatalogLookup::for($tenant);
        $chips = [];

        foreach (array_slice($scope['categories'], 0, 8) as $id) {
            $label = $lookup->label('category', $id);

            if ($label !== null) {
                $parts = explode(' › ', $label);
                $chips[] = end($parts);
            }
        }

        $brands = $scope['brands'] === [] ? [] : $lookup->search('brand', null);

        foreach (array_slice($scope['brands'], 0, 8) as $id) {
            $chips[] = $brands[$id] ?? $lookup->label('brand', $id) ?? $id;
        }

        return $chips;
    }

    /**
     * A few products within the scope, read once per scope and language; sample cards otherwise.
     *
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function products(Tenant $tenant, array $scope, string $locale): array
    {
        $placeholders = array_fill(0, self::SAMPLE_PRODUCTS, ['title' => null, 'brand' => null, 'price' => null, 'compare_at' => null, 'image' => null]);

        if ($scope['categories'] === [] && $scope['brands'] === []) {
            return [$placeholders, true];
        }

        $key = md5(json_encode([$scope, $locale]));

        if ($this->sampleKey !== $key) {
            $this->sampleKey = $key;
            $this->sampleProducts = $this->readProducts($tenant, $scope, $locale);
        }

        return $this->sampleProducts === null || $this->sampleProducts === []
            ? [$placeholders, true]
            : [$this->sampleProducts, false];
    }

    /**
     * @param  array{categories: list<string>, brands: list<string>}  $scope
     * @return list<array<string, mixed>>|null
     */
    private function readProducts(Tenant $tenant, array $scope, string $locale): ?array
    {
        if (HomeStoreHealth::isDown($tenant->id)) {
            return null;
        }

        $context = in_array($locale, CommerceContext::languages(), true) ? new CommerceContext($locale) : null;

        try {
            $page = HomeStoreHealth::read(fn () => app(LandingPageService::class)->products(
                $tenant, ['product_scope' => $scope], null, null, ProductSort::Default, self::SAMPLE_PRODUCTS, null, $context,
            ));
        } catch (\Throwable $exception) {
            HomeStoreHealth::failed($tenant->id, $exception, ['while' => 'previewing a landing page']);

            return null;
        }

        $money = fn (?Money $money): ?string => $money ? "{$money->currency} {$money->toDecimal()}" : null;

        return array_values(array_map(fn (Product $product): array => [
            'title' => $product->title,
            'brand' => $product->brand,
            'price' => $money($product->minPrice),
            'compare_at' => $product->compareAtPrice && $product->minPrice && $product->compareAtPrice->amount > $product->minPrice->amount
                ? $money($product->compareAtPrice)
                : null,
            'image' => $product->featuredImage?->url ?? ($product->images[0]->url ?? null),
        ], array_slice($page->items, 0, self::SAMPLE_PRODUCTS)));
    }
}
