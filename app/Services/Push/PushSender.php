<?php

namespace App\Services\Push;

use App\Jobs\SendPushBatch;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ClientLanguages;
use App\Services\Push\Firebase\FirebaseException;
use App\Services\Push\Firebase\FirebaseMessaging;
use App\Services\Push\Firebase\FirebaseNotConfigured;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Bus;
use InvalidArgumentException;
use Throwable;

/**
 * Sends a portal push to one of PushAudience's targets through the client's Firebase project
 * and records the send. Up to INLINE_LIMIT devices are sent right away; larger audiences go
 * out in queued batches of BATCH_SIZE devices (status `sending` until the last one is done).
 * Card 8.10: a push can also be scheduled; it is recorded with its data and sent when due.
 * Card 9.4: a push can be written in several of the client's languages; each device gets the text in
 * its app's language (else the default language's), in its own group of batches.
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

    /**
     * @param  array<string, array{title?: string, message?: string}>  $translations  card 9.4: the title and message in
     *                                                                                the client's other languages; devices in
     *                                                                                such a language get it (else $title, $message)
     */
    public function send(Tenant $tenant, ?User $sender, string $target, array $options, string $title, string $message, ?array $data = null, array $translations = []): PushSend
    {
        $audience = $this->audience->count($tenant, $target, $options);

        $send = new PushSend([
            'tenant_id' => $tenant->id,
            'user_id' => $sender?->id,
            'target' => $target,
            'target_options' => self::recordedOptions($tenant, $target, $options) ?: null,
            'title' => $title,
            'message' => $message,
            'translations' => self::translations($tenant, $target, $translations),
            'data' => $data ?: null,
        ]);

        return $this->go($send, $tenant, $audience);
    }

    /**
     * Card 8.10: records the push to go out at $at (stored in UTC); `push:send-scheduled` sends it
     * then, to the audience as it is at that time. The counts recorded now are an estimate.
     */
    public function schedule(Tenant $tenant, ?User $sender, string $target, array $options, string $title, string $message, ?array $data, CarbonInterface $at, array $translations = []): PushSend
    {
        $audience = $this->audience->count($tenant, $target, $options);

        return PushSend::create([
            'tenant_id' => $tenant->id,
            'user_id' => $sender?->id,
            'target' => $target,
            'target_options' => self::recordedOptions($tenant, $target, $options) ?: null,
            'title' => $title,
            'message' => $message,
            'translations' => self::translations($tenant, $target, $translations),
            'data' => $data ?: null,
            'customer_count' => $audience['customers'],
            'device_count' => $audience['devices'],
            'recipients' => null,
            'failed_count' => 0,
            'status' => PushSend::STATUS_SCHEDULED,
            'scheduled_at' => $at->copy()->utc(),
        ]);
    }

    /**
     * Sends a scheduled push that is due. Claimed with a conditional update first, so two
     * schedulers never send it twice; a push cancelled in the meantime is left alone. An
     * audience that no longer works (e.g. the customer's details were erased) fails the send.
     */
    public function sendScheduled(PushSend $send): ?PushSend
    {
        $claimed = PushSend::whereKey($send->id)
            ->where('status', PushSend::STATUS_SCHEDULED)
            ->update(['status' => PushSend::STATUS_SENDING]);

        if ($claimed === 0) {
            return null;
        }

        $send->refresh();
        $tenant = $send->tenant;

        if (! $tenant) {
            return null;
        }

        try {
            $audience = $this->audience->count($tenant, $send->target, $send->target_options ?? []);
        } catch (InvalidArgumentException $e) {
            $send->update(['status' => PushSend::STATUS_FAILED, 'recipients' => 0, 'error' => $e->getMessage(), 'sent_at' => now()]);

            return $send;
        }

        return $this->go($send, $tenant, $audience);
    }

    /**
     * Sends a recorded (or about to be recorded) push now: up to INLINE_LIMIT devices right
     * away, more in queued batches.
     *
     * @param  array{customers: int, devices: int}  $audience
     */
    private function go(PushSend $send, Tenant $tenant, array $audience): PushSend
    {
        $target = $send->target;
        $options = $send->target_options ?? [];
        $data = $send->data;
        $texts = self::texts($send, $tenant);

        $send->fill(['customer_count' => $audience['customers'], 'device_count' => $audience['devices'], 'sent_at' => now()]);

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
        $tokens = fn (?string $language) => $this->audience->pushTokens($tenant, $target, $options, self::BATCH_SIZE, $language);

        if ($audience['devices'] <= self::INLINE_LIMIT) {
            try {
                foreach ($texts as [$language, $title, $message]) {
                    if (($group = $tokens($language)->all()) !== []) {
                        $this->deliver($send, $group, $title, $message, $data);
                    }
                }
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
        $jobs = [];

        foreach ($texts as [$language, $title, $message]) {
            foreach ($tokens($language)->chunk(self::BATCH_SIZE) as $chunk) {
                $jobs[] = new SendPushBatch($sendId, $chunk->values()->all(), $title, $message, $data);
            }
        }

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
            $result = $this->firebase->send($send->tenant, $tokens, $title, $message, $data, PushSend::analyticsLabel($send->id));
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

    /**
     * Card 9.4: what each group of devices gets, as [device language (null: every device), title, message].
     * Without translations, everyone gets the title and message. With them, each of the client's languages
     * is a group (devices in no language of the client's count as the default one); a language without its
     * own title or message gets the default one.
     *
     * @return list<array{0: ?string, 1: string, 2: string}>
     */
    public static function texts(PushSend $send, Tenant $tenant): array
    {
        $translations = is_array($send->translations) ? $send->translations : [];

        if ($translations === [] || $send->target === PushAudience::LANGUAGE) {
            return [[null, $send->title, $send->message]];
        }

        return array_map(fn (string $code): array => [
            $code,
            is_string($translations[$code]['title'] ?? null) && $translations[$code]['title'] !== '' ? $translations[$code]['title'] : $send->title,
            is_string($translations[$code]['message'] ?? null) && $translations[$code]['message'] !== '' ? $translations[$code]['message'] : $send->message,
        ], ClientLanguages::codesOf($tenant));
    }

    /**
     * The translations as recorded: the client's languages other than the default, with a title or message.
     * None for a push to one language (it is written in that language).
     *
     * @param  array<string, mixed>  $translations
     * @return array<string, array{title?: string, message?: string}>|null
     */
    private static function translations(Tenant $tenant, string $target, array $translations): ?array
    {
        if ($target === PushAudience::LANGUAGE) {
            return null;
        }

        $kept = [];

        foreach (array_diff(ClientLanguages::codesOf($tenant), [$tenant->defaultLanguage()]) as $code) {
            $text = array_filter([
                'title' => is_string($translations[$code]['title'] ?? null) ? trim($translations[$code]['title']) : '',
                'message' => is_string($translations[$code]['message'] ?? null) ? trim($translations[$code]['message']) : '',
            ], fn (string $value): bool => $value !== '');

            if ($text !== []) {
                $kept[$code] = $text;
            }
        }

        return $kept === [] ? null : $kept;
    }

    /**
     * Card 9.3: with the picked countries (checked against the client's), which "By country" needs.
     */
    private static function recordedOptions(Tenant $tenant, string $target, array $options): array
    {
        $recorded = match ($target) {
            PushAudience::CUSTOMER => ['customer_id' => (string) $options['customer_id']],
            PushAudience::ORDERED_RECENTLY => ['days' => PushAudience::days($options)],
            PushAudience::LANGUAGE => ['language' => (string) $options['language']],
            default => [],
        };

        $countries = $target === PushAudience::CUSTOMER ? [] : PushAudience::countries($tenant, $options, required: $target === PushAudience::COUNTRY);

        return $countries === [] ? $recorded : $recorded + ['countries' => $countries];
    }
}
