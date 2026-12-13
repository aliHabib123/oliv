<?php

namespace App\Services\Push;

use App\Jobs\SendPushBatch;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Push\Firebase\FirebaseException;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Push\Firebase\FirebaseNotConfigured;
use Illuminate\Support\Facades\Bus;
use Throwable;

/**
 * Sends a portal push to one of PushAudience's targets through the client's Firebase project
 * and records the send. Up to INLINE_LIMIT devices are sent right away; larger audiences go
 * out in queued batches of BATCH_SIZE devices (status `sending` until the last one is done).
 */
class PushSender
{
    /** Small enough that a batch finishes well inside SendPushBatch::$timeout (see its comment). */
    public const INLINE_LIMIT = 200;

    public const BATCH_SIZE = 200;

    public function __construct(
        private PushAudience $audience,
        private FirebaseMessaging $firebase,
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

        try {
            $this->firebase->serviceAccount($tenant);
        } catch (FirebaseNotConfigured $e) {
            $send->fill(['status' => PushSend::STATUS_FAILED, 'recipients' => 0, 'failed_count' => $audience['devices'], 'error' => $e->getMessage()])->save();

            return $send;
        }

        if ($audience['devices'] === 0) {
            $send->fill(['status' => PushSend::STATUS_NO_DEVICES, 'recipients' => 0])->save();

            return $send;
        }

        $send->fill(['status' => PushSend::STATUS_SENDING, 'recipients' => 0, 'failed_count' => 0])->save();
        $send->setRelation('tenant', $tenant);
        $tokens = $this->audience->pushTokens($tenant, $target, $options, self::BATCH_SIZE);

        if ($audience['devices'] <= self::INLINE_LIMIT) {
            try {
                $this->deliver($send, $tokens->all(), $title, $message, $data);
            } finally {
                self::finish($send->id);
            }

            return $send->refresh();
        }

        // One access token for every batch: fetched (and cached) here, so jobs don't each sign in.
        try {
            $this->firebase->accessToken($tenant, $this->firebase->serviceAccount($tenant));
        } catch (FirebaseException $e) {
            $send->update(['error' => $e->getMessage()]);
            self::finish($send->id);

            return $send->refresh();
        }

        $sendId = $send->id;
        $jobs = $tokens->chunk(self::BATCH_SIZE)
            ->map(fn ($chunk) => new SendPushBatch($sendId, $chunk->values()->all(), $title, $message, $data))
            ->all();

        Bus::batch($jobs)
            ->name("push-send-{$sendId}")
            ->allowFailures()
            ->finally(static fn () => PushSender::finish($sendId))
            ->dispatch();

        return $send->refresh();
    }

    /**
     * Sends to these devices and adds the ones FCM accepted to the send's recipients. Never
     * throws: an unexpected error is reported and those devices count as not reached. A batch
     * that ends after the send was finished (e.g. a job outliving its timeout) finishes it again.
     *
     * @param  list<string>  $tokens
     */
    public function deliver(PushSend $send, array $tokens, string $title, string $message, ?array $data = null): void
    {
        try {
            $result = $this->firebase->send($send->tenant, $tokens, $title, $message, $data);
        } catch (FirebaseException $e) {
            $result = ['sent' => 0, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            report($e);
            $result = ['sent' => 0, 'error' => 'Sending stopped on an unexpected error.'];
        }

        PushSend::whereKey($send->id)->increment('recipients', $result['sent']);

        if ($result['error'] !== null) {
            PushSend::whereKey($send->id)->whereNull('error')->update(['error' => $result['error']]);
        }

        if (PushSend::whereKey($send->id)->value('status') !== PushSend::STATUS_SENDING) {
            self::finish($send->id);
        }
    }

    /**
     * The final status, worked out from the counted audience and the devices FCM accepted only,
     * so it can run again at any time and gives the same, current answer. Devices that failed,
     * were removed as unregistered or were never tried all count as failed.
     */
    public static function finish(int $sendId): void
    {
        $send = PushSend::find($sendId);

        if (! $send) {
            return;
        }

        $sent = (int) $send->recipients;
        $devices = max((int) $send->device_count, $sent);
        $failed = $devices - $sent;

        $send->update([
            'status' => match (true) {
                $failed === 0 => PushSend::STATUS_SENT,
                $sent > 0 => PushSend::STATUS_PARTIAL,
                default => PushSend::STATUS_FAILED,
            },
            'device_count' => $devices,
            'failed_count' => $failed,
            'error' => $failed === 0 ? null : ($send->error ?? "{$failed} device(s) were not reached: removed since the send started, or their batch did not finish."),
        ]);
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
