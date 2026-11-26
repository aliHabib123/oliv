<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessShopperDataRequest;
use App\Models\ShopperDataRequest;
use App\Services\Commerce\Shopify\ShopifyCompliance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Shopify's mandatory compliance webhooks (card 3.14). Each is recorded as a privacy request
 * per client on the shop and handled by a queued job, so Shopify gets its 200 at once. A shop
 * with no client here has nothing to handle and still gets a 200. Shopify retries a delivery
 * with the same X-Shopify-Webhook-Id; a repeat is not recorded twice.
 */
class ShopifyComplianceController extends Controller
{
    public function customersDataRequest(Request $request): JsonResponse
    {
        return $this->record($request, ShopperDataRequest::TYPE_EXPORT);
    }

    public function customersRedact(Request $request): JsonResponse
    {
        return $this->record($request, ShopperDataRequest::TYPE_ERASE_CUSTOMER);
    }

    public function shopRedact(Request $request): JsonResponse
    {
        return $this->record($request, ShopperDataRequest::TYPE_ERASE_CLIENT);
    }

    private function record(Request $request, string $type): JsonResponse
    {
        $payload = $request->json()->all();
        $shopper = ShopifyCompliance::shopper($payload);
        $context = ['topic' => $request->header('X-Shopify-Topic'), 'type' => $type];

        if ($type !== ShopperDataRequest::TYPE_ERASE_CLIENT && $shopper->isEmpty()) {
            Log::warning('Shopify compliance webhook names no customer', $context);

            return response()->json(['ok' => false, 'error' => 'No customer in the request.'], 422);
        }

        $tenants = $request->attributes->get('shopify_tenants', collect());
        $deliveryId = $request->header('X-Shopify-Webhook-Id') ?: null;
        $requestIds = [];

        foreach ($tenants as $tenant) {
            $attributes = [
                'type' => $type,
                'status' => ShopperDataRequest::STATUS_PENDING,
                'platform_request_id' => ShopifyCompliance::requestId($payload),
                'customer_hash' => $shopper->customerId() ? ShopperDataRequest::hashCustomer($tenant->id, $shopper->customerId()) : null,
                'subject' => $type === ShopperDataRequest::TYPE_ERASE_CLIENT ? null : $shopper->toArray(),
            ];

            $dataRequest = $deliveryId
                ? ShopperDataRequest::firstOrCreate(['tenant_id' => $tenant->id, 'delivery_id' => $deliveryId], $attributes)
                : ShopperDataRequest::create(['tenant_id' => $tenant->id] + $attributes);

            if ($dataRequest->wasRecentlyCreated) {
                ProcessShopperDataRequest::dispatch($dataRequest->id);
            }

            $requestIds[] = $dataRequest->id;
        }

        Log::info('Shopify compliance webhook received', $context + [
            'tenant_ids' => $tenants->pluck('id')->all(),
            'request_ids' => $requestIds,
        ]);

        return response()->json(['ok' => true]);
    }
}
