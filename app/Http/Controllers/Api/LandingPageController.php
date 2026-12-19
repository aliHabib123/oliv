<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveCommerceContext;
use App\Http\Resources\Commerce\CommercePayload;
use App\Http\Responses\CustomerError;
use App\Services\Commerce\Data\ProductSort;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Commerce\IdCodec;
use App\Services\LandingPages\LandingPageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * Event landing pages (card 3.21, contracts/landing-pages/v1). Errors use the customer/v1 shape.
 * An unknown, unpublished or out-of-dates handle is the same 404 not_found for the page and its products.
 */
class LandingPageController extends Controller
{
    public function __construct(
        private LandingPageService $pages,
        private IdCodec $ids,
    ) {}

    #[OA\Get(
        path: '/v1/landing-pages/{handle}',
        tags: ['Content'],
        summary: 'An event landing page: banner, widget sections and the product filter chips (contracts/landing-pages/v1/landing_page.schema.json)',
        description: 'Opened from a link {type: landing_page, value: handle}. Served only while published, inside starts_at/ends_at (UTC) and for the shopper\'s country (card 9.3: X-Country or country, resolved as on /v1/home; a page the client limited to other countries is 404); otherwise 404 not_found, the same as an unknown handle. Sections the client limited to other countries are left out. Widgets follow the home\'s rules (any home section type except announcement_bar and hero, at most 6, of the types the client\'s theme allows, visible and in schedule; store-filled grids arrive as plain items). The theme is the home\'s (GET /v1/home). Filter chip titles are read from the store in each of the client\'s languages; a category whose name the store can\'t give right now is left out of the chips. An unknown country is ignored, as on /v1/home.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(name: 'handle', in: 'path', required: true, description: 'Lowercase letters, numbers and single dashes, up to 64', schema: new OA\Schema(type: 'string', example: 'back-to-school'))]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Response(response: 200, description: 'The page', content: new OA\JsonContent(properties: [
        new OA\Property(property: 'ok', type: 'boolean', example: true),
        new OA\Property(property: 'version', type: 'integer', example: 1),
        new OA\Property(property: 'handle', type: 'string', example: 'back-to-school'),
        new OA\Property(property: 'title', type: 'object', description: 'localized_text: language code => text', example: ['en' => 'Back to school', 'ar' => 'العودة إلى المدارس']),
        new OA\Property(property: 'banner', type: 'object', nullable: true, description: '{image: {url, ratio: "banner", alt?}, title?, text?, cta?: {label, link}}'),
        new OA\Property(property: 'sections', type: 'array', items: new OA\Items(type: 'object'), description: 'Home section envelopes (sections/v1)'),
        new OA\Property(property: 'products', type: 'object', properties: [
            new OA\Property(property: 'filters', type: 'object', properties: [
                new OA\Property(property: 'categories', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'string'),
                    new OA\Property(property: 'title', type: 'object', description: 'localized_text'),
                ])),
                new OA\Property(property: 'brands', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'id', type: 'string'),
                    new OA\Property(property: 'name', type: 'string'),
                ])),
            ]),
        ]),
        new OA\Property(property: 'starts_at', type: 'string', format: 'date-time', nullable: true, example: '2026-08-01T00:00:00Z'),
        new OA\Property(property: 'ends_at', type: 'string', format: 'date-time', nullable: true, example: '2026-09-15T23:59:59Z'),
    ]))]
    #[OA\Response(response: 404, description: 'not_found: no such page, unpublished or outside its dates (or an unknown X-App-Key)', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function show(Request $request, string $handle): JsonResponse
    {
        if (! $tenant = $request->attributes->get('tenant')) {
            return $this->notFound($request);
        }

        $page = $this->pages->build($tenant, $handle, $request->attributes->get(ResolveCommerceContext::ATTRIBUTE));

        return $page === null ? $this->notFound($request) : response()->json($page);
    }

    #[OA\Get(
        path: '/v1/landing-pages/{handle}/products',
        tags: ['Content'],
        summary: 'The landing page\'s products, within the categories and/or brands the client picked (contracts/landing-pages/v1/products.schema.json)',
        description: 'Exactly a catalog product page (as /v1/catalog/products) with facets always []. Products are in any of the page\'s categories and, when it has brands, by one of them. category and brand (one chip id each from products.filters) narrow within that. With several categories and no category chip, a page can come back short (even empty) with has_next_page true: keep paging. Paging: after = page.end_cursor; repeat category, brand and sort unchanged.',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(name: 'handle', in: 'path', required: true, schema: new OA\Schema(type: 'string', example: 'back-to-school'))]
    #[OA\Parameter(ref: '#/components/parameters/CommerceLanguage')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryHeader')]
    #[OA\Parameter(ref: '#/components/parameters/CommerceCountryQuery')]
    #[OA\Parameter(name: 'category', in: 'query', required: false, description: 'One id from products.filters.categories', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'brand', in: 'query', required: false, description: 'One id from products.filters.brands', schema: new OA\Schema(type: 'string'))]
    #[OA\Parameter(name: 'sort', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: ['default', 'best_selling', 'newest', 'price_asc', 'price_desc', 'title_asc', 'title_desc']))]
    #[OA\Parameter(name: 'first', in: 'query', required: false, schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 20))]
    #[OA\Parameter(name: 'after', in: 'query', required: false, description: 'page.end_cursor from the previous page', schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 200, description: 'A page of products', content: new OA\JsonContent(ref: '#/components/schemas/CommerceProductPage'))]
    #[OA\Response(response: 404, description: 'not_found, as for the page', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 422, description: 'validation_failed: a category or brand that isn\'t one of the page\'s chips, a bad sort/first/after, or an unknown country', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 429, description: 'rate_limited', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    #[OA\Response(response: 503, description: 'store_unavailable: the store could not be reached', content: new OA\JsonContent(ref: '#/components/schemas/CustomerError'))]
    public function products(Request $request, string $handle): JsonResponse
    {
        $tenant = $request->attributes->get('tenant');
        $page = $tenant ? $this->pages->live($tenant, $handle, country: $request->attributes->get(ResolveCommerceContext::ATTRIBUTE)?->country) : null;

        if ($page === null) {
            return $this->notFound($request);
        }

        $validator = Validator::make($request->query(), [
            'category' => ['nullable', 'string', Rule::in($page['product_scope']['categories'])],
            'brand' => ['nullable', 'string', Rule::in($page['product_scope']['brands'])],
            'sort' => ['nullable', Rule::enum(ProductSort::class)],
            'first' => 'nullable|integer|min:1|max:100',
            'after' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return CustomerError::make($request, 'validation_failed', 422, $validator->errors()->toArray());
        }

        $input = $validator->validated();

        try {
            $products = $this->pages->products(
                $tenant,
                $page,
                $input['category'] ?? null,
                $input['brand'] ?? null,
                ProductSort::tryFrom($input['sort'] ?? '') ?? ProductSort::Default,
                (int) ($input['first'] ?? 20),
                $input['after'] ?? null,
                $request->attributes->get(ResolveCommerceContext::ATTRIBUTE),
            );
        } catch (CommerceException $e) {
            Log::warning('Landing page products: store read failed', [
                'tenant_id' => $tenant->id,
                'landing_page_id' => $page['id'],
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);

            return CustomerError::make($request, 'store_unavailable', 503);
        }

        $payload = new CommercePayload($this->ids, $tenant->commercePlatform());

        return response()->json([
            'ok' => true,
            'data' => $payload->make($products->items),
            'page' => ['has_next_page' => $products->hasNextPage, 'end_cursor' => $products->endCursor],
            'facets' => [],
            'total_count' => $products->totalCount,
        ]);
    }

    private function notFound(Request $request): JsonResponse
    {
        return CustomerError::make($request, 'not_found', 404, message: __('customer.errors.landing_page_not_found', [], CustomerError::locale($request)));
    }
}
