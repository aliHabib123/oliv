<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\SignIn\StoreSignInCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Card 8.12: checks how the client's store signs shoppers in, after the client connects or
 * reconnects it. A store that can't be asked is tried again, then left to the nightly check.
 */
class CheckStoreSignIn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public int $tenantId,
    ) {}

    public function handle(StoreSignInCheck $check): void
    {
        $tenant = Tenant::find($this->tenantId);

        if ($tenant && $check->check($tenant) === null && filled($tenant->shopify_admin_token) && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 300);
        }
    }
}
