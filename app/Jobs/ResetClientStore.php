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

    private const WEBHOOKS_NOTE = ' The store is still connected and its webhooks (orders, checkouts) may have been removed, so they are being registered again; you\'ll get a separate alert if that fails.';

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
            $reconnecting = self::restoreWebhooks($tenant);
            $staffAlerts->send(
                "store-reset-skipped:{$tenant->id}",
                'Client store reset skipped',
                sprintf('This run of the store reset of client "%s" was skipped: no reset is pending (the request was dropped or is more than %d minutes old, or the reset already ran). The reset may already have run, fully or in part; check the client.%s If the reset is still wanted, start it again from the Client form.',
                    $tenant->name, ClientStoreReset::PENDING_MINUTES, $reconnecting ? self::WEBHOOKS_NOTE : ''),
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
        $reconnecting = $tenant !== null && self::restoreWebhooks($tenant);

        app(StaffAlerts::class)->send(
            "store-reset-failed:{$this->tenantId}",
            'Client store reset failed',
            sprintf('The store reset of client "%s" did not finish: %s. It may already have run, fully or in part; check the client.%s Run the reset again from the Client form if it is still wanted.',
                $tenant->name ?? "#{$this->tenantId}",
                $exception?->getMessage() ?? 'unknown error',
                $reconnecting ? self::WEBHOOKS_NOTE : '',
            ),
            ['tenant_id' => $this->tenantId, 'requested_by' => $this->requestedById],
        );
    }

    /**
     * A store still connected may have lost its webhooks to an earlier attempt (the reset removes
     * them before deleting anything), so they are registered again; that is safe to repeat.
     */
    private static function restoreWebhooks(Tenant $tenant): bool
    {
        if (blank($tenant->shopify_shop_domain)) {
            return false;
        }

        RegisterStoreWebhooks::dispatch($tenant->id);

        return true;
    }
}
