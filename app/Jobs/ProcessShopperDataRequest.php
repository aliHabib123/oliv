<?php

namespace App\Jobs;

use App\Models\ShopperDataRequest;
use App\Services\Privacy\Shopper;
use App\Services\Privacy\ShopperData;
use App\Services\StaffAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Carries out a privacy request (card 3.14). The job holds only the request id; who it is
 * about stays encrypted on the record and is cleared once done. Logs carry no personal data.
 */
class ProcessShopperDataRequest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300];

    public function __construct(
        public int $requestId,
    ) {}

    public function handle(ShopperData $data, StaffAlerts $alerts): void
    {
        $request = ShopperDataRequest::with('tenant')->find($this->requestId);

        if (! $request || in_array($request->status, [ShopperDataRequest::STATUS_COMPLETED, ShopperDataRequest::STATUS_SKIPPED], true)) {
            return;
        }

        $tenant = $request->tenant;

        if ($request->type === ShopperDataRequest::TYPE_ERASE_CLIENT && $this->alreadyErased($request)) {
            $request->update(['status' => ShopperDataRequest::STATUS_SKIPPED, 'completed_at' => now()]);
            Log::info('Privacy request skipped: client already erased and not reconnected since', [
                'tenant_id' => $tenant->id,
                'request_id' => $request->id,
                'type' => $request->type,
            ]);

            return;
        }

        $shopper = Shopper::fromArray($request->subject ?? []);
        $export = null;

        $summary = match ($request->type) {
            ShopperDataRequest::TYPE_EXPORT => ShopperData::counts($export = $data->export($tenant, $shopper)),
            ShopperDataRequest::TYPE_ERASE_CUSTOMER => $data->eraseCustomer($tenant, $shopper),
            ShopperDataRequest::TYPE_ERASE_CLIENT => $data->eraseClient($tenant),
        };

        $request->update([
            'status' => ShopperDataRequest::STATUS_COMPLETED,
            'summary' => $summary,
            'export' => $export,
            'subject' => null,
            'completed_at' => now(),
        ]);

        Log::info('Privacy request completed', [
            'tenant_id' => $tenant->id,
            'request_id' => $request->id,
            'type' => $request->type,
            'summary' => $summary,
        ]);

        if ($request->type === ShopperDataRequest::TYPE_EXPORT) {
            $alerts->shopperDataExportReady($tenant->id, $request->id, $tenant->name);
        }
    }

    /**
     * A signed shop/redact can be replayed with a new webhook id. Skip it when the client's shopper
     * data was already erased and the client hasn't reconnected its store since; without a connect
     * time, when the last erasure is under REPEAT_ERASE_CLIENT_DAYS old.
     */
    private function alreadyErased(ShopperDataRequest $request): bool
    {
        $last = ShopperDataRequest::where('tenant_id', $request->tenant_id)
            ->where('type', ShopperDataRequest::TYPE_ERASE_CLIENT)
            ->where('status', ShopperDataRequest::STATUS_COMPLETED)
            ->whereKeyNot($request->id)
            ->max('completed_at');

        if ($last === null) {
            return false;
        }

        $last = Carbon::parse($last);
        $connectedAt = $request->tenant->shopify_connected_at;

        return $connectedAt
            ? $connectedAt->lessThanOrEqualTo($last)
            : $last->greaterThan(now()->subDays(ShopperDataRequest::REPEAT_ERASE_CLIENT_DAYS));
    }

    public function failed(?Throwable $exception): void
    {
        $request = ShopperDataRequest::find($this->requestId);

        if (! $request) {
            return;
        }

        $request->update(['status' => ShopperDataRequest::STATUS_FAILED]);

        // Exception messages can hold SQL bindings (emails), so only the class is logged.
        Log::error('Privacy request failed', [
            'tenant_id' => $request->tenant_id,
            'request_id' => $request->id,
            'type' => $request->type,
            'exception' => $exception ? $exception::class : null,
        ]);

        app(StaffAlerts::class)->shopperDataRequestFailed($request->tenant_id, $request->id, $request->type);
    }
}
