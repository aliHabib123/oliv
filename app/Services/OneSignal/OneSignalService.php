<?php

namespace App\Services\OneSignal;

use App\Models\DeviceToken;
use App\Models\Tenant;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;

class OneSignalService
{
    protected string $apiUrl = 'https://onesignal.com/api/v1';

    protected ?string $appId = null;

    protected ?string $apiKey = null;

    public function __construct()
    {
        $this->appId = config('services.onesignal.app_id');
        $this->apiKey = config('services.onesignal.api_key');
    }

    public function sendNotification(
        string $title,
        string $message,
        ?array $data = null,
        ?array $playerIds = null,
        ?int $userId = null,
        bool $sendToAll = false
    ): array {
        if (! $this->appId || ! $this->apiKey) {
            throw new \Exception('OneSignal credentials not configured');
        }

        $payload = [
            'app_id' => $this->appId,
            'headings' => ['en' => $title],
            'contents' => ['en' => $message],
        ];

        if ($data) {
            $payload['data'] = $data;
        }

        if ($sendToAll) {
            $payload['included_segments'] = ['All'];
        } elseif ($playerIds) {
            $payload['include_player_ids'] = $playerIds;
        } elseif ($userId) {
            $payload['filters'] = [
                ['field' => 'tag', 'key' => 'user_id', 'relation' => '=', 'value' => (string) $userId],
            ];
        } else {
            throw new \Exception('No target specified for notification');
        }

        try {
            $response = Http::withHeaders([
                'Authorization' => 'Basic '.$this->apiKey,
                'Content-Type' => 'application/json',
            ])->post($this->apiUrl.'/notifications', $payload);

            if (! $response->successful()) {
                Log::error('OneSignal API error', [
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);

                return [
                    'success' => false,
                    'error' => $response->json('errors')[0] ?? 'Failed to send notification',
                ];
            }

            return [
                'success' => true,
                'id' => $response->json('id'),
                'recipients' => $response->json('recipients'),
            ];
        } catch (\Exception $e) {
            Log::error('OneSignal service error', [
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /** OneSignal accepts at most this many player ids per notification. */
    public const MAX_PLAYER_IDS = 2000;

    /**
     * One notification per MAX_PLAYER_IDS devices. `status` is sent (every batch went
     * out), partial (some failed; `failed` counts their devices) or failed (none went out);
     * `error` is the first batch error.
     *
     * @param  iterable<string>  $playerIds
     * @return array{status: string, success: bool, recipients: int, devices: int, failed: int, ids: list<string>, error: ?string}
     */
    public function sendToDevices(iterable $playerIds, string $title, string $message, ?array $data = null): array
    {
        $recipients = 0;
        $devices = 0;
        $failed = 0;
        $ids = [];
        $error = null;

        foreach (LazyCollection::make(fn () => yield from $playerIds)->chunk(self::MAX_PLAYER_IDS) as $batch) {
            $batch = $batch->values()->all();
            $devices += count($batch);

            try {
                $result = $this->sendNotification(title: $title, message: $message, data: $data, playerIds: $batch);
            } catch (\Exception $e) {
                $result = ['success' => false, 'error' => $e->getMessage()];
            }

            if ($result['success']) {
                $recipients += (int) ($result['recipients'] ?? 0);
                $ids[] = $result['id'] ?? null;
            } else {
                $failed += count($batch);
                $error ??= $result['error'] ?? 'Failed to send notification';
            }
        }

        $status = match (true) {
            $devices === 0 => 'failed',
            $failed === 0 => 'sent',
            $failed < $devices => 'partial',
            default => 'failed',
        };

        return [
            'status' => $status,
            'success' => $status !== 'failed',
            'recipients' => $recipients,
            'devices' => $devices,
            'failed' => $failed,
            'ids' => array_values(array_filter($ids)),
            'error' => $devices === 0 ? 'No registered devices found' : $error,
        ];
    }

    public function sendToTenantUsers(Tenant $tenant, string $title, string $message, ?array $data = null, ?int $specificUserId = null): array
    {
        $query = DeviceToken::where('tenant_id', $tenant->id)
            ->where('provider', 'onesignal');

        if ($specificUserId) {
            $query->where('user_id', $specificUserId);
        }

        $tokens = $query->pluck('push_token')->toArray();

        if (empty($tokens)) {
            return [
                'success' => false,
                'error' => 'No registered devices found',
            ];
        }

        return $this->sendNotification(
            title: $title,
            message: $message,
            data: $data,
            playerIds: $tokens
        );
    }

    public function sendToAllTenantDevices(Tenant $tenant, string $title, string $message, ?array $data = null): array
    {
        return $this->sendToTenantUsers($tenant, $title, $message, $data);
    }

    public function sendToSpecificUser(Tenant $tenant, int $userId, string $title, string $message, ?array $data = null): array
    {
        return $this->sendToTenantUsers($tenant, $title, $message, $data, $userId);
    }
}
