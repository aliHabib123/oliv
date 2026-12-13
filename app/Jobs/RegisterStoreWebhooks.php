<?php

namespace App\Jobs;

use App\Models\Tenant;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\StaffAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Subscribes a client's store to the webhooks YottoCode handles (card 3.14), after the client
 * connects or reconnects it. Store errors are retried with backoff, then handed to staff;
 * they never reach the connect flow.
 */
class RegisterStoreWebhooks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public int $tenantId,
    ) {}

    public function handle(CommerceManager $commerce): void
    {
        $tenant = Tenant::find($this->tenantId);

        if (! $tenant) {
            return;
        }

        try {
            $topics = $commerce->forTenant($tenant)->registerWebhooks();
        } catch (CommerceException $exception) {
            Log::warning('Store webhooks not registered', ['tenant_id' => $tenant->id, 'attempt' => $this->attempts(), 'error' => $exception->getMessage()]);

            $this->attempts() < $this->tries
                ? $this->release($this->backoff[$this->attempts() - 1] ?? 300)
                : $this->fail($exception);

            return;
        }

        Log::info('Store webhooks registered', ['tenant_id' => $tenant->id, 'topics' => $topics]);
    }

    public function failed(?Throwable $exception): void
    {
        $tenant = Tenant::find($this->tenantId);

        app(StaffAlerts::class)->send(
            "store-webhooks:{$this->tenantId}",
            'Store webhooks not registered',
            sprintf('The store of client "%s" did not accept the webhook subscriptions (orders, checkouts). Check the store connection, then run `php artisan commerce:register-webhooks --client=%d`.', $tenant->name ?? "#{$this->tenantId}", $this->tenantId),
            ['tenant_id' => $this->tenantId],
        );
    }
}
