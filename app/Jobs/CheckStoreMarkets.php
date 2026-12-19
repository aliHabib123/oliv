<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Countries\StoreMarketsCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Card 9.1: reads the countries the client's store sells to, after the client connects or reconnects
 * it. A store that can't be read is tried again, then left to the nightly check.
 */
class CheckStoreMarkets implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public int $tenantId,
    ) {}

    public function handle(StoreMarketsCheck $check): void
    {
        $tenant = Tenant::find($this->tenantId);

        if ($tenant && $check->check($tenant) === null && filled($tenant->shopify_admin_token) && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);
        }
    }
}
