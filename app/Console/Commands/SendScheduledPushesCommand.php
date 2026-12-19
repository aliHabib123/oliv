<?php

namespace App\Console\Commands;

use App\Models\PushSend;
use App\Services\Push\PushSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * Card 8.10: sends portal pushes whose scheduled time has come. Runs every minute
 * (routes/console.php); each push is claimed before it is sent, so it goes out once.
 */
class SendScheduledPushesCommand extends Command
{
    protected $signature = 'push:send-scheduled';

    protected $description = 'Send scheduled push notifications that are due';

    public function handle(PushSender $sender): int
    {
        $sent = 0;

        PushSend::where('status', PushSend::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->each(function (PushSend $send) use ($sender, &$sent): void {
                try {
                    if ($sender->sendScheduled($send)) {
                        $sent++;
                    }
                } catch (Throwable $e) {
                    report($e);
                    // Never left "sending": the status from what reached devices so far (run again by any batch still going).
                    PushSend::whereKey($send->id)->where('status', PushSend::STATUS_SENDING)
                        ->update(['error' => 'Sending stopped on an unexpected error.', 'sent_at' => now()]);
                    PushSender::finish($send->id);
                }
            });

        $this->info("Sent {$sent} scheduled push notification(s).");

        return self::SUCCESS;
    }
}
