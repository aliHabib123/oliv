<?php

namespace App\Services\Push;

use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OneSignal\OneSignalService;

/**
 * Sends a portal push to one of PushAudience's targets and records the send.
 */
class PushSender
{
    public function __construct(
        private PushAudience $audience,
        private OneSignalService $oneSignal,
    ) {}

    public function send(Tenant $tenant, ?User $sender, string $target, array $options, string $title, string $message, ?array $data = null): PushSend
    {
        $audience = $this->audience->count($tenant, $target, $options);

        $send = new PushSend([
            'tenant_id' => $tenant->id,
            'user_id' => $sender?->id,
            'target' => $target,
            'target_options' => self::recordedOptions($target, $options) ?: null,
            'title' => $title,
            'message' => $message,
            'customer_count' => $audience['customers'],
            'device_count' => $audience['devices'],
        ]);

        if ($audience['devices'] === 0) {
            $send->fill(['status' => PushSend::STATUS_NO_DEVICES, 'recipients' => 0])->save();

            return $send;
        }

        $result = $this->oneSignal->sendToDevices(
            $this->audience->pushTokens($tenant, $target, $options, OneSignalService::MAX_PLAYER_IDS),
            $title,
            $message,
            $data,
        );

        $send->fill([
            'status' => match ($result['status']) {
                'sent' => PushSend::STATUS_SENT,
                'partial' => PushSend::STATUS_PARTIAL,
                default => PushSend::STATUS_FAILED,
            },
            'device_count' => $result['devices'] ?: $audience['devices'],
            'recipients' => $result['recipients'],
            'failed_count' => $result['failed'],
            'error' => $result['error'],
        ])->save();

        return $send;
    }

    private static function recordedOptions(string $target, array $options): array
    {
        return match ($target) {
            PushAudience::CUSTOMER => ['customer_id' => (string) $options['customer_id']],
            PushAudience::ORDERED_RECENTLY => ['days' => PushAudience::days($options)],
            default => [],
        };
    }
}
