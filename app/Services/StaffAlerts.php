<?php

namespace App\Services;

use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Problems staff must act on: logged as critical and sent to every staff user (super_admin)
 * as a Filament notification in the admin panel. Sent once per key per window.
 */
class StaffAlerts
{
    /**
     * Credentials stay broken until someone fixes them: one reminder per gateway per window.
     */
    public const CREDENTIALS_WINDOW_SECONDS = 6 * 3600;

    /**
     * @param  string  $key  Includes the client (tenant_id) so one client's alert never silences another's.
     * @return bool False when the same alert was already sent within the window.
     */
    public function send(string $key, string $title, string $body, array $context = [], int $windowSeconds = 86400): bool
    {
        if (! Cache::add("staff-alert:{$key}", now()->toIso8601String(), $windowSeconds)) {
            Log::info('Staff alert already sent in this window', ['key' => $key, ...$context]);

            return false;
        }

        Log::critical("Staff alert: {$title}", ['key' => $key, 'body' => $body, ...$context]);

        try {
            $staff = User::whereHas('roles', fn ($query) => $query->where('name', 'super_admin'))->get();

            Notification::make()
                ->title($title)
                ->body($body)
                ->danger()
                ->sendToDatabase($staff);
        } catch (\Throwable $e) {
            Log::error('Staff alert: could not notify staff in the admin panel', ['key' => $key, 'error' => $e->getMessage()]);
        }

        return true;
    }

    public function pspCredentialsRejected(int $tenantId, int $gatewayId, string $gatewayType, ?string $clientName): bool
    {
        return $this->send(
            "psp-credentials:{$tenantId}:{$gatewayId}",
            'Payment provider rejected our credentials',
            sprintf('%s refused the credentials of client "%s" (gateway #%d). Payments for this client cannot be verified until they are fixed.', $gatewayType, $clientName ?? "#{$tenantId}", $gatewayId),
            ['tenant_id' => $tenantId, 'gateway_id' => $gatewayId, 'gateway_type' => $gatewayType],
            self::CREDENTIALS_WINDOW_SECONDS,
        );
    }

    /**
     * A shopper asked the client's store for their data: staff download the export from
     * Privacy requests and give it to the client.
     */
    public function shopperDataExportReady(int $tenantId, int $requestId, ?string $clientName): bool
    {
        return $this->send(
            "shopper-data-export:{$tenantId}:{$requestId}",
            'Customer data request ready',
            sprintf('A customer of client "%s" asked for the data we hold about them (privacy request #%d). Download the export from Privacy requests and send it to the client; the store platform expects it within 30 days.', $clientName ?? "#{$tenantId}", $requestId),
            ['tenant_id' => $tenantId, 'request_id' => $requestId],
        );
    }

    public function shopperDataRequestFailed(int $tenantId, int $requestId, string $type): bool
    {
        return $this->send(
            "shopper-data-failed:{$tenantId}:{$requestId}",
            'Privacy request failed',
            sprintf('Privacy request #%d (%s) for client #%d could not be completed after retries. Retry it from Privacy requests.', $requestId, $type, $tenantId),
            ['tenant_id' => $tenantId, 'request_id' => $requestId, 'type' => $type],
        );
    }
}
