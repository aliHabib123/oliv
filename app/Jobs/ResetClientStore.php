<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Models\User;
use App\Services\ClientStoreReset;
use App\Services\StaffAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Card 6.6: one client's store reset (ClientStoreReset), asked for by its owner or staff. An
 * attempt that fails before the data is deleted is retried; when every attempt fails the request
 * is dropped (the client may ask again), the store's webhooks are registered again and staff are
 * told. It runs only while the request is pending: once a reset has run, or the request is
 * dropped or too old, the client may be setting up again, and that is never deleted.
 */
class ResetClientStore implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    /** As long as a request counts as pending (Tenant::storeResetPending()). */
    public int $uniqueFor = ClientStoreReset::PENDING_MINUTES * 60;

    public function __construct(
        public int $tenantId,
        public ?int $requestedById = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(ClientStoreReset $reset, StaffAlerts $staffAlerts): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant) {
            return;
        }

        if (! $tenant->storeResetPending()) {
            Log::warning('Client store reset skipped: no reset pending', ['tenant_id' => $tenant->id, 'requested_at' => $tenant->store_reset_requested_at?->toIso8601String()]);
            $staffAlerts->send(
                "store-reset-skipped:{$tenant->id}",
                'Client store reset skipped',
                sprintf('A store reset of client "%s" was not run: it had already run, or the request was dropped or more than %d minutes old. Nothing was deleted. If the reset is still wanted, start it again from the Client form.', $tenant->name, ClientStoreReset::PENDING_MINUTES),
                ['tenant_id' => $tenant->id, 'requested_by' => $this->requestedById],
            );

            return;
        }

        $reset->reset($tenant, $this->requestedById ? User::find($this->requestedById) : null);
    }

    public function failed(?Throwable $exception): void
    {
        app(ClientStoreReset::class)->abandon($this->tenantId);

        $tenant = Tenant::find($this->tenantId);

        // Nothing was deleted, so the store is still connected, but its webhooks may already have
        // been removed (ClientStoreReset::reset() does that first).
        $reconnecting = $tenant !== null && filled($tenant->shopify_shop_domain);

        if ($reconnecting) {
            RegisterStoreWebhooks::dispatch($tenant->id);
        }

        app(StaffAlerts::class)->send(
            "store-reset-failed:{$this->tenantId}",
            'Client store reset failed',
            sprintf('The store reset of client "%s" did not finish: %s. Nothing was deleted and the client can use the portal as before.%s Run the reset again from the Client form if it is still wanted.',
                $tenant->name ?? "#{$this->tenantId}",
                $exception?->getMessage() ?? 'unknown error',
                $reconnecting ? ' The store\'s webhooks (orders, checkouts) may have been removed, so they are being registered again; you\'ll get a separate alert if that fails.' : '',
            ),
            ['tenant_id' => $this->tenantId, 'requested_by' => $this->requestedById],
        );
    }
}
