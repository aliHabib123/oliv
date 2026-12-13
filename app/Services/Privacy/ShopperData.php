<?php

namespace App\Services\Privacy;

use App\Models\Cart;
use App\Models\CartEvent;
use App\Models\CheckoutEvent;
use App\Models\CheckoutSession;
use App\Models\CustomerToken;
use App\Models\DeviceToken;
use App\Models\KnownCustomer;
use App\Models\PaymentTransaction;
use App\Models\PushSend;
use App\Models\ShopifyOrderMapping;
use App\Models\ShopperDataRequest;
use App\Models\Tenant;
use App\Models\WishlistItem;
use App\Services\Push\PushAudience;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Shopper personal data YottoCode holds in its own tables (card 3.14), for privacy requests.
 * The store platform keeps its own copy and handles its own erasure.
 *
 * Where it lives: known_customers (email, name), customer_tokens (sessions),
 * customer_wishlist_items, device_tokens (push tokens linked to a shopper), carts,
 * cart_events and checkout_events (customer id, email, device id), checkout_sessions
 * (email, phone, shipping address, customer id), payment_transactions.psp_session_data
 * (PSP responses, which can echo the buyer), push_sends.target_options (a one-customer
 * push names the customer) and earlier data request exports.
 *
 * Erasing keeps checkout sessions and payments as the client's financial records
 * (amounts, currency, status, line items, store order), with the personal fields emptied.
 */
class ShopperData
{
    /** What an erased payment keeps of psp_session_data: flow state and references, nothing about the buyer. */
    public const PAYMENT_KEYS_KEPT = ['merchant_reference', 'flow', 'wallet', 'wallet_reference', 'outcome_unknown'];

    public const ERASED_DEVICE_ID = 'erased';

    public function export(Tenant $tenant, Shopper $shopper): array
    {
        if ($shopper->isEmpty()) {
            return [];
        }

        $ids = $shopper->customerIds;

        return [
            'customer_ids' => $ids,
            'email' => $shopper->email,
            'profile' => $this->knownCustomers($tenant, $shopper)->get()
                ->map->only(['customer_id', 'email', 'first_name', 'last_name', 'last_seen_at', 'created_at'])->all(),
            'wishlist' => WishlistItem::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->orderBy('id')->get()
                ->map->only(['product_id', 'created_at'])->all(),
            'sign_ins' => CustomerToken::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->orderBy('id')->get()
                ->map->only(['created_at', 'last_used_at', 'expires_at', 'revoked_at'])->all(),
            'devices' => DeviceToken::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->orderBy('id')->get()
                ->map->only(['provider', 'platform', 'device_type', 'app_version', 'created_at', 'last_active_at'])->all(),
            'carts' => $this->carts($tenant, $shopper)->orderBy('id')->get()
                ->map->only(['device_id', 'last_activity_at', 'created_at'])->all(),
            'cart_activity' => $this->events(CartEvent::query(), $tenant, $shopper)->orderBy('id')->get()
                ->map->only(['event_type', 'product_id', 'variant_id', 'quantity', 'price', 'created_at'])->all(),
            'checkout_activity' => $this->events(CheckoutEvent::query(), $tenant, $shopper)->orderBy('id')->get()
                ->map->only(['event_type', 'line_items', 'subtotal_price', 'total_price', 'completed_at', 'created_at'])->all(),
            'checkouts' => $this->sessions($tenant, $shopper)->with(['paymentTransactions', 'shopifyOrderMapping'])->orderBy('id')->get()
                ->map(fn (CheckoutSession $session) => [
                    ...$session->only(['session_uuid', 'status', 'amount', 'currency', 'customer_email', 'customer_phone', 'shipping_address', 'line_items', 'created_at']),
                    'order' => $session->shopifyOrderMapping?->shopify_order_name,
                    'payments' => $session->paymentTransactions
                        ->map->only(['psp_type', 'status', 'amount', 'currency', 'created_at'])->values()->all(),
                ])->all(),
            'push_messages' => $this->pushSends($tenant, $shopper)->orderBy('id')->get()
                ->map->only(['title', 'message', 'created_at'])->all(),
        ];
    }

    /**
     * Row counts per section of an export, for logs and the staff list.
     *
     * @return array<string, int>
     */
    public static function counts(array $export): array
    {
        return collect($export)->filter(fn ($value) => is_array($value) && array_is_list($value) && $value !== [] && is_array($value[0]))
            ->map(fn (array $rows) => count($rows))
            ->all();
    }

    /**
     * @return array<string, int> rows changed per table
     */
    public function eraseCustomer(Tenant $tenant, Shopper $shopper): array
    {
        if ($shopper->isEmpty()) {
            return [];
        }

        $ids = $shopper->customerIds;

        return DB::transaction(fn () => [
            'checkout_sessions' => $this->emptySessions($this->sessions($tenant, $shopper)),
            'known_customers' => $this->knownCustomers($tenant, $shopper)->delete(),
            'customer_wishlist_items' => WishlistItem::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->delete(),
            'device_tokens' => DeviceToken::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->delete(),
            'customer_tokens' => CustomerToken::where('tenant_id', $tenant->id)->whereIn('customer_id', $ids)->delete(),
            'carts' => $this->carts($tenant, $shopper)->delete(),
            'cart_events' => $this->events(CartEvent::query(), $tenant, $shopper)
                ->update(['shopify_customer_id' => null, 'customer_email' => null, 'device_id' => self::ERASED_DEVICE_ID]),
            'checkout_events' => $this->events(CheckoutEvent::query(), $tenant, $shopper)
                ->update(['shopify_customer_id' => null, 'customer_email' => null, 'device_id' => self::ERASED_DEVICE_ID]),
            'push_sends' => $this->pushSends($tenant, $shopper)->update(['target_options' => null]),
            'shopper_data_requests' => ShopperDataRequest::where('tenant_id', $tenant->id)
                ->whereIn('customer_hash', array_map(fn (string $id) => ShopperDataRequest::hashCustomer($tenant->id, $id), $ids))
                ->where(fn ($query) => $query->whereNotNull('export')->orWhereNotNull('subject'))
                ->where('status', '!=', ShopperDataRequest::STATUS_PENDING)
                ->update(['export' => null, 'subject' => null]),
        ]);
    }

    /**
     * Every shopper's data for the client. The client account, its users, settings, content,
     * payment gateways, subscription and store connection are kept.
     *
     * @return array<string, int> rows changed per table
     */
    public function eraseClient(Tenant $tenant): array
    {
        return DB::transaction(fn () => [
            'checkout_sessions' => $this->emptySessions(CheckoutSession::where('tenant_id', $tenant->id)),
            'known_customers' => KnownCustomer::where('tenant_id', $tenant->id)->delete(),
            'customer_wishlist_items' => WishlistItem::where('tenant_id', $tenant->id)->delete(),
            'device_tokens' => DeviceToken::where('tenant_id', $tenant->id)->delete(),
            'customer_tokens' => CustomerToken::where('tenant_id', $tenant->id)->delete(),
            'checkout_events' => CheckoutEvent::where('tenant_id', $tenant->id)->delete(),
            'cart_events' => CartEvent::where('tenant_id', $tenant->id)->delete(),
            'carts' => Cart::where('tenant_id', $tenant->id)->delete(),
            'push_sends' => PushSend::where('tenant_id', $tenant->id)->where('target', PushAudience::CUSTOMER)
                ->whereNotNull('target_options')->update(['target_options' => null]),
            'shopper_data_requests' => ShopperDataRequest::where('tenant_id', $tenant->id)
                ->where(fn ($query) => $query->whereNotNull('export')->orWhereNotNull('subject'))
                ->where('status', '!=', ShopperDataRequest::STATUS_PENDING)
                ->update(['export' => null, 'subject' => null]),
        ]);
    }

    private function emptySessions(Builder $sessions): int
    {
        $count = 0;

        $sessions->with('paymentTransactions')->chunkById(100, function ($chunk) use (&$count): void {
            foreach ($chunk as $session) {
                $session->forceFill([
                    'customer_email' => '',
                    'customer_phone' => '',
                    'customer_id' => null,
                    'shipping_address' => [],
                ])->save();

                $session->paymentTransactions->each(fn (PaymentTransaction $transaction) => $transaction->forceFill([
                    'psp_session_data' => Arr::only($transaction->psp_session_data ?? [], self::PAYMENT_KEYS_KEPT) ?: null,
                ])->save());

                $count++;
            }
        });

        return $count;
    }

    private function sessions(Tenant $tenant, Shopper $shopper): Builder
    {
        return CheckoutSession::where('tenant_id', $tenant->id)->where(function (Builder $query) use ($tenant, $shopper): void {
            $query->whereIn('customer_id', $shopper->customerIds);

            if ($shopper->email !== null) {
                // A guest checkout without an email carries the client's own fallback address.
                $query->orWhere(fn (Builder $query) => $query
                    ->whereRaw('lower(customer_email) = ?', [$shopper->email])
                    ->where('customer_email_is_guest_fallback', false));
            }

            if ($shopper->phone !== null) {
                $query->orWhere('customer_phone', $shopper->phone);
            }

            if ($shopper->orderIds !== []) {
                $query->orWhereIn('id', ShopifyOrderMapping::where('tenant_id', $tenant->id)
                    ->whereIn('shopify_order_id', $shopper->orderIds)
                    ->select('checkout_session_id'));
            }
        });
    }

    private function knownCustomers(Tenant $tenant, Shopper $shopper): Builder
    {
        return KnownCustomer::where('tenant_id', $tenant->id)->where(function (Builder $query) use ($shopper): void {
            $query->whereIn('customer_id', $shopper->customerIds);

            if ($shopper->email !== null) {
                $query->orWhereRaw('lower(email) = ?', [$shopper->email]);
            }
        });
    }

    private function carts(Tenant $tenant, Shopper $shopper): Builder
    {
        return Cart::where('tenant_id', $tenant->id)->where(fn (Builder $query) => $query
            ->whereIn('customer_id', $shopper->customerIds)
            ->orWhereIn('shopify_customer_id', $shopper->customerIds));
    }

    private function events(Builder $events, Tenant $tenant, Shopper $shopper): Builder
    {
        return $events->where('tenant_id', $tenant->id)->where(function (Builder $query) use ($shopper): void {
            $query->whereIn('shopify_customer_id', $shopper->customerIds);

            if ($shopper->email !== null) {
                $query->orWhereRaw('lower(customer_email) = ?', [$shopper->email]);
            }
        });
    }

    private function pushSends(Tenant $tenant, Shopper $shopper): Builder
    {
        return PushSend::where('tenant_id', $tenant->id)
            ->where('target', PushAudience::CUSTOMER)
            ->whereIn('target_options->customer_id', $shopper->customerIds);
    }
}
