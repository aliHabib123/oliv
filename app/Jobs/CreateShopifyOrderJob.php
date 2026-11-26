<?php

namespace App\Jobs;

use App\Exceptions\InvalidStateTransitionException;
use App\Exceptions\OrderPlacementInProgressException;
use App\Models\CheckoutSession;
use App\Services\Checkout\CheckoutSessionService;
use App\Services\StaffAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateShopifyOrderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public array $backoff = [10, 30, 60, 120, 300];

    public function __construct(
        private int $checkoutSessionId,
    ) {}

    public function handle(CheckoutSessionService $sessionService): void
    {
        $session = CheckoutSession::find($this->checkoutSessionId);

        if (! $session) {
            Log::error('CreateShopifyOrderJob: session not found', ['id' => $this->checkoutSessionId]);

            return;
        }

        if ($session->isInState(CheckoutSession::STATUS_ORDER_CREATED)) {
            return;
        }

        // Must be in authorized or captured state
        if (! $session->isInState(CheckoutSession::STATUS_AUTHORIZED) &&
            ! $session->isInState(CheckoutSession::STATUS_CAPTURED)) {
            Log::warning('CreateShopifyOrderJob: session not in authorized/captured state', [
                'session_uuid' => $session->session_uuid,
                'status' => $session->status,
            ]);

            return;
        }

        $transaction = $session->paidTransaction();
        if (! $transaction) {
            Log::error('CreateShopifyOrderJob: no payment transaction found', [
                'session_uuid' => $session->session_uuid,
            ]);

            return;
        }

        // Reuses an order created on an earlier attempt; only marking it paid is retried.
        try {
            $mapping = $sessionService->finishOrder($session, $transaction);
        } catch (OrderPlacementInProgressException) {
            $this->release(30);

            return;
        } catch (InvalidStateTransitionException $e) {
            Log::warning('CreateShopifyOrderJob: session moved on before the order was placed', ['session_uuid' => $session->session_uuid, 'error' => $e->getMessage()]);

            return;
        }

        Log::info('CreateShopifyOrderJob: order created', [
            'session_uuid' => $session->session_uuid,
            'order_id' => $mapping->shopify_order_id,
        ]);
    }

    public function failed(\Throwable $exception): void
    {
        $session = CheckoutSession::find($this->checkoutSessionId);

        // Handed to staff: a later confirm or webhook only alerts, never places a second order.
        $handedOver = $session
            ? app(CheckoutSessionService::class)->handOrderToStaff($session, 'Shopify order creation failed after retries: '.$exception->getMessage())
            : null;

        if ($handedOver) {
            app(StaffAlerts::class)->send(
                "order-failed:{$session->tenant_id}:{$session->id}",
                'Paid checkout without an order',
                $handedOver === CheckoutSession::REVIEW_MARK_PAID_FAILED
                    ? "The store order {$session->shopifyOrderMapping?->shopify_order_name} for checkout {$session->session_uuid} was created but could not be marked paid after retries. The shopper has paid: mark the order paid in the store."
                    : "The store order for checkout {$session->session_uuid} could not be created after retries. The shopper has paid: create the order by hand or refund.",
                ['tenant_id' => $session->tenant_id, 'session_uuid' => $session->session_uuid, 'review_reason' => $handedOver],
            );
        }

        Log::error('CreateShopifyOrderJob: permanently failed', [
            'checkout_session_id' => $this->checkoutSessionId,
            'error' => $exception->getMessage(),
        ]);
    }
}
