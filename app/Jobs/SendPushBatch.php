<?php

namespace App\Jobs;

use App\Models\PushSend;
use App\Services\Push\PushSender;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One slice of a large portal push (card 3.20): sends to these devices through FCM and adds
 * the outcome to the PushSend. Not retried, so a device never gets the push twice; the
 * batch's finally callback records the send's final status.
 */
class SendPushBatch implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * Under the queue's retry_after (90 s), so a batch is never handed to a second worker while it
     * still sends. Worst case: PushSender::BATCH_SIZE / FirebaseMessaging::CONCURRENCY rounds of
     * HTTP_TIMEOUT each, plus one token request (4 x 10 s + 10 s).
     */
    public int $timeout = 80;

    public bool $failOnTimeout = true;

    /**
     * @param  list<string>  $tokens
     */
    public function __construct(
        public int $pushSendId,
        public array $tokens,
        public string $title,
        public string $message,
        public ?array $data = null,
    ) {}

    public function handle(PushSender $sender): void
    {
        $send = PushSend::with('tenant')->find($this->pushSendId);

        if (! $send?->tenant) {
            return;
        }

        $sender->deliver($send, $this->tokens, $this->title, $this->message, $this->data);
    }
}
