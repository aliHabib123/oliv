<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Resources\Commerce\CommercePayload;
use App\Services\ClientLanguages;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Money;
use App\Services\Commerce\Data\Page;
use App\Services\Commerce\Data\ProductPage;
use App\Services\Commerce\Data\ProductQuery;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\IdCodec;
use App\Services\Countries\ClientCountries;
use App\Services\Countries\StoreMarketsCheck;
use App\Support\CountryPhoneCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Read-only catalog for the client's store, whatever platform it runs on.
 * Ids are opaque: send back exactly what the API returned.
 */
class CatalogController extends Controller
{
    private const LIST_PARAMETERS = [
        'collection_id', 'collection_slug', 'brand', 'type', 'tag', 'option', 'available',
        'min_price', 'max_price', 'currency', 'facet', 'sort', 'first', 'after',
    ];

    public function __construct(
        private IdCodec $ids,
    ) {}

    #[OA\Get(
        path: '/v1/catalog/products',
        tags: ['Catalog'],
        summary: 'List products, optionally within a collection or category, with filters, sort and cursor paging',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'collection_id', in: 'query', required: false, description: 'Collection id (a category\'s collection_id works too)', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'collection_slug', in: 'query', required: false, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'brand[]', in: 'query', required: false, description: 'Brand ids', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'type[]', in: 'query', required: false, description: 'Product types', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'tag[]', in: 'query', required: false, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'option[Size][]', in: 'query', required: false, description: 'Option values by option name, e.g. option[Size][]=M. Without a collection, stores may only sort these by relevance or price.', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'available', in: 'query', required: false, schema: new OA\Schema(type: 'boolean'))]
    #[OA\Parameter(name: 'min_price', in: 'query', required: false, description: 'Minor units (e.g. 1250 = 12.50)', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'max_price', in: 'query', required: false, description: 'Minor units', schema: new OA\Schema(type: 'integer'))]
    #[OA\Parameter(name: 'currency', in: 'query', required: false, description: 'ISO 4217 code; required with min_price/max_price', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'facet[]', in: 'query', required: false, description: 'Facet value tokens from a previous response', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['default', 'best_selling', 'newest', 'price_asc', 'price_desc', 'title_asc', 'title_desc']))]
    #[OA\Parameter(name: 'first', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20))]
    #[OA\Parameter(name: 'after', in: 'query', required: false, description: 'page.end_cursor from the previous page', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'A page of products', content: new OA\JsonContent(ref: '#/components/schemas/CommerceProductPage'))]
    #[OA\Response(response: 404, description: 'Tenant or collection not found')]
    #[OA\Response(response: 422, description: 'Validation error (including an unknown country) or filter not supported by the store')]
    public function products(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $request->validate($this->listRules());

        return $this->productPage($provider, $provider->products($this->productQuery($request, $provider)));
    }

    #[OA\Get(
        path: '/v1/catalog/search',
        tags: ['Catalog'],
        summary: 'Search products, with facets; accepts the same filters as /v1/catalog/products, including collection_id/collection_slug to search within a collection',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'q', in: 'query', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'collection_id', in: 'query', required: false, description: 'Only products in this collection. Pages can come back short; keep paging while has_next_page is true.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'collection_slug', in: 'query', required: false, schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'facet[]', in: 'query', required: false, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Parameter(name: 'sort', in: 'query', required: false, description: 'Stores that can\'t sort search results this way fall back to relevance', schema: new OA\Schema(type: 'string', enum: ['default', 'best_selling', 'newest', 'price_asc', 'price_desc', 'title_asc', 'title_desc']))]
    #[OA\Parameter(name: 'first', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20))]
    #[OA\Parameter(name: 'after', in: 'query', required: false, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'A page of matching products', content: new OA\JsonContent(ref: '#/components/schemas/CommerceProductPage'))]
    #[OA\Response(response: 404, description: 'Collection not found')]
    #[OA\Response(response: 429, description: 'Too many requests; searches within a collection have a tighter limit')]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function search(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $validated = $request->validate(['q' => 'required|string|max:200'] + $this->listRules());

        return $this->productPage($provider, $provider->search($validated['q'], $this->productQuery($request, $provider)));
    }

    #[OA\Get(
        path: '/v1/catalog/product',
        tags: ['Catalog'],
        summary: 'Product detail by id or slug',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'id', in: 'query', required: false, description: 'Product id (required without slug). Ids saved by older app builds are accepted too.', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'slug', in: 'query', required: false, description: 'Product slug (required without id)', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'The product', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', ref: '#/components/schemas/CommerceProduct'),
    ]))]
    #[OA\Response(response: 404, description: 'Product not found')]
    public function product(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $validated = $request->validate([
            'id' => 'required_without:slug|nullable|string|max:255',
            'slug' => 'required_without:id|nullable|string|max:255',
        ]);

        $payload = $this->payload($provider);
        $product = isset($validated['id'])
            ? $provider->product($payload->decode($validated['id']))
            : $provider->productBySlug($validated['slug']);

        if (! $product) {
            return response()->json(['ok' => false, 'error' => 'Product not found'], 404);
        }

        return response()->json(['ok' => true, 'data' => $payload->make($product)]);
    }

    #[OA\Get(
        path: '/v1/catalog/products/by-ids',
        tags: ['Catalog'],
        summary: 'Products by id, in the order given; unknown ids are skipped (home product rails)',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'ids[]', in: 'query', required: true, description: 'Up to 50 product ids; a comma-separated string is accepted too', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string')))]
    #[OA\Response(response: 200, description: 'Products', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceProduct')),
    ]))]
    #[OA\Response(response: 422, description: 'Validation error')]
    public function productsByIds(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $ids = $request->input('ids');
        $request->merge(['ids' => is_string($ids) ? array_filter(array_map('trim', explode(',', $ids))) : $ids]);
        $validated = $request->validate(['ids' => 'required|array|max:50', 'ids.*' => 'string|max:255']);

        $payload = $this->payload($provider);

        return response()->json([
            'ok' => true,
            'data' => $payload->make($provider->productsByIds($payload->decodeMany($validated['ids']))),
        ]);
    }

    #[OA\Get(
        path: '/v1/catalog/collections',
        tags: ['Catalog'],
        summary: 'Collections in the store',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'first', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 250, default: 50))]
    #[OA\Parameter(name: 'after', in: 'query', required: false, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'A page of collections', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceCollection')),
        new OA\Property(property: 'page', ref: '#/components/schemas/CommercePageInfo'),
    ]))]
    public function collections(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $validated = $request->validate(['first' => 'integer|min:1|max:250', 'after' => 'nullable|string|max:255']);
        $page = $provider->collections((int) ($validated['first'] ?? 50), $validated['after'] ?? null);

        return response()->json([
            'ok' => true,
            'data' => $this->payload($provider)->make($page->items),
            'page' => $this->pageInfo($page),
        ]);
    }

    #[OA\Get(
        path: '/v1/catalog/categories',
        tags: ['Catalog'],
        summary: 'The store\'s category tree (from its navigation menu)',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Response(response: 200, description: 'Top-level categories with nested children', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceCategory')),
    ]))]
    public function categories(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        return response()->json(['ok' => true, 'data' => $this->payload($provider)->make($provider->categories())]);
    }

    #[OA\Get(
        path: '/v1/catalog/brands',
        tags: ['Catalog'],
        summary: 'Brands in the store',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'q', in: 'query', required: false, description: 'Case-insensitive name filter', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 500, default: 100))]
    #[OA\Response(response: 200, description: 'Brands, sorted by name', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/CommerceBrand')),
    ]))]
    public function brands(Request $request): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $validated = $request->validate(['q' => 'nullable|string|max:100', 'limit' => 'integer|min:1|max:500']);

        return response()->json([
            'ok' => true,
            'data' => $this->payload($provider)->make($provider->brands($validated['q'] ?? null, (int) ($validated['limit'] ?? 100))),
        ]);
    }

    #[OA\Get(
        path: '/v1/catalog/languages',
        tags: ['Catalog'],
        summary: 'The client\'s languages: the store\'s published languages that YottoCode supports and the client allows (contracts/catalog/v1/languages)',
        description: 'Answered from the languages the client allows (Settings > Languages; staff can edit them too). Until some are stored, the store is read once and its supported languages are stored. Never empty: English only when the store offers none of the supported languages.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Response(response: 200, description: 'At least one language; the default first', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'object', properties: [
            new OA\Property(property: 'default_language', type: 'string', example: 'en'),
            new OA\Property(property: 'languages', type: 'array', items: new OA\Items(properties: [
                new OA\Property(property: 'code', type: 'string', description: 'Language code with an optional region, e.g. en, ar, en-GB', example: 'ar'),
                new OA\Property(property: 'name', type: 'string', description: 'The language\'s name in itself', example: 'العربية'),
            ])),
        ]),
    ]))]
    #[OA\Response(response: 503, description: 'No languages stored yet and the store is unavailable')]
    public function languages(Request $request, ClientLanguages $clientLanguages): JsonResponse
    {
        if (! $provider = $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $tenant = $request->attributes->get('tenant');

        if (! ClientLanguages::hasStored($tenant)) {
            $clientLanguages->refresh($tenant, $provider);
        }

        return response()->json([
            'ok' => true,
            'data' => ['default_language' => $tenant->defaultLanguage(), 'languages' => $tenant->contentLanguages()],
        ]);
    }

    #[OA\Get(
        path: '/v1/catalog/countries',
        tags: ['Catalog'],
        summary: 'The countries the client\'s app offers: the store\'s countries (its markets) the client picked, with their currency (contracts/catalog/v1/countries)',
        description: 'Card 9.1: read from the store on connect and nightly; until then the store is read once. Names are in the shopper\'s language (Accept-Language), else the client\'s default language. Send the chosen code as X-Country: a country not listed here, or none, is treated as default_country everywhere. A store that sells to no country yet gives an empty list and a null default_country (the store\'s own defaults apply). phone_code is the international calling code, null for a territory without one.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Response(response: 200, description: 'The countries, in the store\'s order; empty only when the store sells to none', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean'),
        new OA\Property(property: 'data', type: 'object', properties: [
            new OA\Property(property: 'default_country', type: 'string', nullable: true, example: 'AE'),
            new OA\Property(property: 'countries', type: 'array', items: new OA\Items(properties: [
                new OA\Property(property: 'code', type: 'string', description: 'ISO 3166-1 alpha-2', example: 'AE'),
                new OA\Property(property: 'name', type: 'string', example: 'United Arab Emirates'),
                new OA\Property(property: 'flag', type: 'string', example: '🇦🇪'),
                new OA\Property(property: 'currency', type: 'object', properties: [
                    new OA\Property(property: 'code', type: 'string', description: 'ISO 4217', example: 'AED'),
                    new OA\Property(property: 'symbol', type: 'string', example: 'د.إ'),
                ]),
                new OA\Property(property: 'phone_code', type: 'string', nullable: true, example: '+971'),
            ])),
        ]),
    ]))]
    #[OA\Response(response: 503, description: 'No countries read yet and the store isn\'t connected or can\'t be reached')]
    public function countries(Request $request, StoreMarketsCheck $check): JsonResponse
    {
        if (! $this->provider($request)) {
            return $this->tenantNotFound();
        }

        $tenant = $request->attributes->get('tenant');

        // Nothing read yet: ask the store now. A store that answers with no country gets an empty list.
        if (! ClientCountries::hasStored($tenant) && $check->check($tenant) === null) {
            return response()->json(['ok' => false, 'error' => 'Store unavailable.'], 503);
        }

        $language = $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->language;

        return response()->json([
            'ok' => true,
            'data' => [
                'default_country' => ClientCountries::defaultOf($tenant),
                'countries' => array_map(fn (array $country) => [
                    'code' => $country['code'],
                    'name' => ClientCountries::name($country, $language, $tenant),
                    'flag' => ClientCountries::flag($country['code']),
                    'currency' => ['code' => $country['currency'], 'symbol' => $country['currency_symbol'] ?? $country['currency']],
                    'phone_code' => CountryPhoneCodes::of($country['code']),
                ], ClientCountries::of($tenant)),
            ],
        ]);
    }

    private function listRules(): array
    {
        return [
            'collection_id' => 'nullable|string|max:255',
            'collection_slug' => 'nullable|string|max:255',
            'brand' => 'array|max:20',
            'brand.*' => 'string',
            'type' => 'array|max:20',
            'type.*' => 'string',
            'tag' => 'array|max:20',
            'tag.*' => 'string',
            'option' => 'array|max:20',
            'option.*' => 'array|max:20',
            'option.*.*' => 'string',
            'available' => 'boolean',
            'min_price' => 'integer|min:0',
            'max_price' => 'integer|min:0',
            'currency' => 'required_with:min_price,max_price|string|size:3',
            'facet' => 'array|max:20',
            'facet.*' => 'string',
            'sort' => [Rule::enum(ProductSort::class)],
            'first' => 'integer|min:1|max:100',
            'after' => 'nullable|string|max:255',
        ];
    }

    private function productQuery(Request $request, CommerceProvider $provider): ProductQuery
    {
        $input = $request->only(self::LIST_PARAMETERS);
        $payload = $this->payload($provider);
        $money = fn (string $key) => isset($input[$key]) ? new Money((int) $input[$key], $input['currency']) : null;

        return new ProductQuery(
            collectionId: isset($input['collection_id']) ? $payload->decode($input['collection_id']) : null,
            collectionSlug: $input['collection_slug'] ?? null,
            brands: $payload->decodeMany(Arr::wrap($input['brand'] ?? [])),
            productTypes: array_values(Arr::wrap($input['type'] ?? [])),
            tags: array_values(Arr::wrap($input['tag'] ?? [])),
            options: array_map(fn ($values) => array_values(Arr::wrap($values)), $input['option'] ?? []),
            available: isset($input['available']) ? $request->boolean('available') : null,
            minPrice: $money('min_price'),
            maxPrice: $money('max_price'),
            facetTokens: array_values(Arr::wrap($input['facet'] ?? [])),
            sort: ProductSort::tryFrom($input['sort'] ?? '') ?? ProductSort::Default,
            first: (int) ($input['first'] ?? 20),
            after: $input['after'] ?? null,
        );
    }

    private function productPage(CommerceProvider $provider, ProductPage $page): JsonResponse
    {
        $payload = $this->payload($provider);

        return response()->json([
            'ok' => true,
            'data' => $payload->make($page->items),
            'page' => $this->pageInfo($page),
            'facets' => $payload->make($page->facets),
            'total_count' => $page->totalCount,
        ]);
    }

    private function pageInfo(Page $page): array
    {
        return ['has_next_page' => $page->hasNextPage, 'end_cursor' => $page->endCursor];
    }

    private function provider(Request $request): ?CommerceProvider
    {
        return $request->attributes->get('tenant') ? app(CommerceProvider::class) : null;
    }

    private function payload(CommerceProvider $provider): CommercePayload
    {
        return new CommercePayload($this->ids, $provider->platform());
    }

    private function tenantNotFound(): JsonResponse
    {
        return response()->json(['ok' => false, 'error' => 'Tenant not found'], 404);
    }
}
