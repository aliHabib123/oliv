<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\ClientLanguages;
use App\Services\Commerce\Exceptions\CommerceException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Reads a client's languages from its store after the client connects or reconnects it, while the
 * client has none stored (card 3.18). A stored set is never overwritten here: staff may have edited
 * it; they take the store's list again with "Use the store's languages" on the Client form. Store errors are retried with backoff; after that the stored languages stay as they are (with
 * none stored, the first GET /v1/catalog/languages reads the store again).
 */
class SyncClientLanguages implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public int $tenantId,
    ) {}

    public function handle(ClientLanguages $languages): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant || ClientLanguages::hasStored($tenant)) {
            return;
        }

        try {
            $languages->refresh($tenant);
        } catch (CommerceException $exception) {
            Log::warning('Client languages not read from the store', ['tenant_id' => $tenant->id, 'attempt' => $this->attempts(), 'error' => $exception->getMessage()]);

            if ($this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }
        }
    }
}
