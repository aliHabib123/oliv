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
use Throwable;

/**
 * Card 6.6: one client's store reset (ClientStoreReset), asked for by its owner or staff. The
 * reset is safe to repeat, so a failed attempt is retried; when every attempt fails the request
 * is dropped (the client may ask again) and staff are told.
 */
class ResetClientStore implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(
        public int $tenantId,
        public ?int $requestedById = null,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(ClientStoreReset $reset): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant) {
            return;
        }

        $reset->reset($tenant, $this->requestedById ? User::find($this->requestedById) : null);
    }

    public function failed(?Throwable $exception): void
    {
        app(ClientStoreReset::class)->abandon($this->tenantId);

        $tenant = Tenant::find($this->tenantId);

        app(StaffAlerts::class)->send(
            "store-reset-failed:{$this->tenantId}",
            'Client store reset failed',
            sprintf('The store reset of client "%s" did not finish: %s. Some of their data may still be there. Run the reset again from the Client form.', $tenant->name ?? "#{$this->tenantId}", $exception?->getMessage() ?? 'unknown error'),
            ['tenant_id' => $this->tenantId, 'requested_by' => $this->requestedById],
        );
    }
}
