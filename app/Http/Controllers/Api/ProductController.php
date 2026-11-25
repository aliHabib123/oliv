<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Commerce\Contracts\CommerceProvider;
use App\Services\Commerce\Data\Variant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * Legacy helper kept in its old shape until backlog B5; new apps read variants from /v1/catalog/product.
 */
class ProductController extends Controller
{
    /** The old endpoint listed at most this many variants. */
    private const MAX_VARIANTS = 10;

    #[OA\Get(
        path: '/v1/products/{productId}/default-variant',
        tags: ['Products'],
        summary: 'Get product default variant',
        security: [['XAppKey' => []]]
    )]
    #[OA\Parameter(
        name: 'productId',
        in: 'path',
        required: true,
        description: 'Product id as the store knows it (numeric ids are accepted)',
        schema: new OA\Schema(type: 'string')
    )]
    #[OA\Response(
        response: 200,
        description: 'Product variant details',
        content: new OA\JsonContent(
            properties: [
                new OA\Property(property: 'ok', type: 'boolean'),
                new OA\Property(property: 'product_id', type: 'string'),
                new OA\Property(property: 'variant', type: 'object'),
                new OA\Property(property: 'all_variants', type: 'array', items: new OA\Items),
            ]
        )
    )]
    #[OA\Response(response: 404, description: 'Product or tenant not found')]
    #[OA\Response(response: 400, description: 'Bad request')]
    public function getDefaultVariant(Request $request, string $productId): JsonResponse
    {
        try {
            $tenant = $request->attributes->get('tenant');

            if (! $tenant) {
                return response()->json(['error' => 'Tenant not resolved'], 404);
            }

            $product = app(CommerceProvider::class)->product($productId);

            if (! $product) {
                return response()->json(['error' => 'Product not found'], 404);
            }

            $variants = array_map($this->legacyVariant(...), array_slice($product->variants, 0, self::MAX_VARIANTS));

            return response()->json([
                'ok' => true,
                'product_id' => $product->id,
                'variant' => $variants[0] ?? null,
                'all_variants' => $variants,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'ok' => false,
                'error' => $e->getMessage(),
            ], 400);
        }
    }

    private function legacyVariant(Variant $variant): array
    {
        return [
            'id' => $variant->id,
            'title' => $variant->title,
            'priceV2' => ['amount' => $variant->price->toDecimal(), 'currencyCode' => $variant->price->currency],
            'availableForSale' => $variant->available,
        ];
    }
}
